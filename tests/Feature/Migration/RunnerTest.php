<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Jobs\RunMigration;
use App\Migration\Guards\ServersDiffer;
use App\Migration\Guards\SourceIsDown;
use App\Migration\Guards\SourceUnchanged;
use App\Migration\Guards\TargetIsDormant;
use App\Migration\Guards\TargetNotLive;
use App\Migration\Guards\TargetQuiet;
use App\Migration\MigrationRunner;
use App\Migration\Pipelines;
use App\Migration\Steps as S;
use App\Models\MigrationRun;
use App\Models\SiteMigration;
use App\Support\KeepAlive;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AskingStep;
use Tests\Support\Fixtures;
use Tests\Support\FlakyStep;
use Tests\Support\GuardedStep;
use Tests\Support\SecretLoggingStep;
use Tests\Support\SkippedStep;
use Tests\Support\SlowStep;
use Tests\Support\StepA;
use Tests\Support\StepB;
use Tests\Support\StepLog;
use Tests\Support\StopAndContinueStep;
use Tests\Support\StoppingStep;
use Tests\Support\WaitingStep;

require_once __DIR__.'/../../Support/StubSteps.php';

/** @param  array<int, class-string>  $steps */
function stubRun(SiteMigration $migration, array $steps, RunType $type = RunType::Rehearsal): MigrationRun
{
    $run = $migration->runs()->create(['type' => $type, 'status' => RunStatus::Pending]);

    foreach ($steps as $position => $class) {
        $run->steps()->create(['position' => $position, 'step' => $class, 'label' => app($class)->label(), 'status' => StepStatus::Pending]);
    }

    return $run;
}

function statuses(MigrationRun $run): array
{
    return $run->steps()->get()->map(fn ($step) => $step->status->value)->all();
}

beforeEach(function () {
    StepLog::reset();
    $this->runner = app(MigrationRunner::class);
    $this->migration = Fixtures::migration(['status' => MigrationStatus::Rehearsing]);
});

// ----- executing ---------------------------------------------------------------

it('runs steps in order and records the outcome', function () {
    $run = stubRun($this->migration, [StepA::class, SkippedStep::class, StepB::class]);

    expect($this->runner->execute($run))->toBeTrue();

    $run->refresh();

    expect(StepLog::$ran)->toBe(['A', 'B'])
        ->and($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->finished_at)->not->toBeNull()
        ->and(statuses($run))->toBe(['done', 'skipped', 'done'])
        ->and($run->steps()->first()->log)->toContain('A ran')
        ->and($run->steps()->get()[1]->log)->toContain('Skipped: nothing to do.')
        ->and($this->migration->fresh()->status)->toBe(MigrationStatus::Rehearsed)
        ->and($this->migration->fresh()->rehearsed_at)->not->toBeNull();
});

it('sets the right status when each kind of run succeeds', function (RunType $type, MigrationStatus $from, MigrationStatus $to) {
    $this->migration->update(['status' => $from, 'source_alert' => 'old alert']);

    $this->runner->execute(stubRun($this->migration, [StepA::class], $type));

    expect($this->migration->fresh()->status)->toBe($to);
})->with([
    [RunType::Rehearsal, MigrationStatus::Rehearsing, MigrationStatus::Rehearsed],
    [RunType::Final, MigrationStatus::Finalizing, MigrationStatus::CutOver],
    [RunType::Abort, MigrationStatus::Finalizing, MigrationStatus::Rehearsed],
    [RunType::Rollback, MigrationStatus::CutOver, MigrationStatus::RolledBack],
    [RunType::Certificates, MigrationStatus::CutOver, MigrationStatus::CutOver],
    [RunType::Complete, MigrationStatus::CutOver, MigrationStatus::Completed],
    [RunType::Discard, MigrationStatus::Rehearsed, MigrationStatus::Discarded],
]);

it('stops at a failed step, leaves the rest untouched and hides secrets in the error', function () {
    StepLog::$failures = 1;
    $run = stubRun($this->migration, [StepA::class, FlakyStep::class, StepB::class]);

    $this->runner->execute($run);

    $failed = $run->steps()->get()[1];

    expect(StepLog::$ran)->toBe(['A', 'flaky'])
        ->and($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and(statuses($run))->toBe(['done', 'failed', 'pending'])
        ->and($failed->error)->toContain('Forge said no')
        ->and($failed->error)->not->toContain(Fixtures::DB_PASSWORD)
        ->and($this->migration->fresh()->status)->toBe(MigrationStatus::Rehearsing);
});

it('resumes at the failed step without running finished steps again', function () {
    Queue::fake();
    StepLog::$failures = 1;
    $run = stubRun($this->migration, [StepA::class, FlakyStep::class, StepB::class]);

    $this->runner->execute($run);
    $this->runner->resume($run);

    Queue::assertPushed(RunMigration::class, fn ($job) => $job->runId === $run->id);

    $this->runner->execute($run->fresh());

    expect(StepLog::$ran)->toBe(['A', 'flaky', 'flaky', 'B'])
        ->and($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and(statuses($run))->toBe(['done', 'done', 'done'])
        ->and($run->steps()->get()[1]->error)->toBeNull();
});

it('pauses for a person and only goes past the question when it is acknowledged', function () {
    Queue::fake();
    $run = stubRun($this->migration, [AskingStep::class, StepB::class]);

    $this->runner->execute($run);

    expect($run->fresh()->status)->toBe(RunStatus::Waiting)
        ->and(statuses($run))->toBe(['waiting', 'pending'])
        ->and($run->steps()->first()->error)->toBe('[ack] Are you sure?');

    // "Check again" asks again.
    $this->runner->resume($run);
    $this->runner->execute($run->fresh());

    expect($run->fresh()->status)->toBe(RunStatus::Waiting)->and(StepLog::$ran)->toBe(['asking', 'asking']);

    // "Continue" records the acknowledgement for that step only.
    $this->runner->resume($run->fresh(), acknowledge: true);
    $this->runner->execute($run->fresh());

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and($run->fresh()->option('acknowledged'))->toBe([AskingStep::class])
        ->and(StepLog::$ran)->toBe(['asking', 'asking', 'asking', 'B']);
});

it('marks a wait that cannot be acknowledged as such', function () {
    StepLog::$failures = 1;
    $run = stubRun($this->migration, [WaitingStep::class]);

    $this->runner->execute($run);

    expect($run->steps()->first()->error)->toBe('Do something outside the tool first.')
        ->and($run->steps()->first()->status)->toBe(StepStatus::Waiting);
});

it('checks a step\'s guards every time it runs, including on retry', function () {
    Queue::fake();
    $run = stubRun($this->migration, [StepA::class, GuardedStep::class]);

    StepLog::$guardHolds = false;
    $this->runner->execute($run);

    expect(StepLog::$ran)->toBe(['A'])
        ->and($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and($run->steps()->get()[1]->error)->toBe('The safety condition does not hold.');

    $this->runner->resume($run);
    $this->runner->execute($run->fresh());

    expect(StepLog::$ran)->toBe(['A'])->and($run->fresh()->status)->toBe(RunStatus::Failed);

    StepLog::$guardHolds = true;
    $this->runner->resume($run->fresh());
    $this->runner->execute($run->fresh());

    expect(StepLog::$ran)->toBe(['A', 'guarded'])->and($run->fresh()->status)->toBe(RunStatus::Succeeded);
});

it('masks known secrets in step logs', function () {
    $this->migration->statePut('target.db.password', 'new-target-password');
    $run = stubRun($this->migration, [SecretLoggingStep::class]);

    $this->runner->execute($run);

    $log = $run->steps()->first()->log;

    expect($log)->toContain('connecting with')
        ->not->toContain(Fixtures::DB_PASSWORD)
        ->not->toContain(Fixtures::STRIPE_SECRET)
        ->not->toContain('new-target-password');
});

it('fails clearly when a run names a step that no longer exists', function () {
    $run = $this->migration->runs()->create(['type' => RunType::Rehearsal, 'status' => RunStatus::Pending]);
    $run->steps()->create(['position' => 0, 'step' => 'App\\Migration\\Steps\\RemovedLongAgo', 'label' => 'Gone', 'status' => StepStatus::Pending]);

    $this->runner->execute($run);

    expect($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and($run->steps()->first()->error)->toContain('older version');
});

it('does nothing for a run that is not pending', function (RunStatus $status) {
    $run = stubRun($this->migration, [StepA::class]);
    $run->update(['status' => $status]);

    $this->runner->execute($run);

    expect(StepLog::$ran)->toBe([])->and($run->fresh()->status)->toBe($status);
})->with([RunStatus::Running, RunStatus::Succeeded, RunStatus::Failed, RunStatus::Waiting, RunStatus::Cancelled]);

it('lets only one worker at a time work on a migration', function () {
    $run = stubRun($this->migration, [StepA::class]);
    $lock = Cache::lock('migration-run:'.$this->migration->id, 60);
    $lock->get();

    expect($this->runner->execute($run))->toBeFalse()
        ->and(StepLog::$ran)->toBe([])
        ->and($run->fresh()->status)->toBe(RunStatus::Pending);

    $lock->release();

    expect($this->runner->execute($run))->toBeTrue()->and(StepLog::$ran)->toBe(['A']);
});

// ----- stopping -------------------------------------------------------------------

it('stops after the step in progress when asked, and can be continued', function () {
    Queue::fake();
    $run = stubRun($this->migration, [StoppingStep::class, StepB::class]);

    $this->runner->execute($run);

    expect(StepLog::$ran)->toBe(['stopping'])
        ->and($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and(statuses($run))->toBe(['done', 'pending'])
        ->and($run->steps()->get()[1]->error)->toBe('Stopped by a user before this step.');

    $this->runner->resume($run);
    $this->runner->execute($run->fresh());

    expect(StepLog::$ran)->toBe(['stopping', 'B'])->and($run->fresh()->status)->toBe(RunStatus::Succeeded);
});

it('carries on when a run is stopped and continued while a step is still working', function () {
    Queue::fake();
    $run = stubRun($this->migration, [StopAndContinueStep::class, StepB::class]);

    $this->runner->execute($run);

    // The job queued by "continue" finds the migration busy; the first worker finishes the run itself.
    expect(StepLog::$ran)->toBe(['stop-continue', 'B'])
        ->and($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and(statuses($run))->toBe(['done', 'done']);
});

it('marks runs whose worker died as failed so they can be retried', function () {
    $dead = stubRun($this->migration, [StepA::class]);
    $dead->update(['status' => RunStatus::Running, 'heartbeat_at' => now()->subMinutes(30)]);
    $dead->steps()->update(['status' => StepStatus::Running]);

    $other = Fixtures::migration(['status' => MigrationStatus::Rehearsing, 'source_site_id' => 77]);
    $alive = stubRun($other, [StepA::class]);
    $alive->update(['status' => RunStatus::Running, 'heartbeat_at' => now()->subSeconds(20)]);

    expect($this->runner->failStale())->toBe(1)
        ->and($dead->fresh()->status)->toBe(RunStatus::Failed)
        ->and($dead->steps()->first()->status)->toBe(StepStatus::Failed)
        ->and($dead->steps()->first()->error)->toContain('stopped responding')
        ->and($alive->fresh()->status)->toBe(RunStatus::Running);
});

it('frees the lock a dead worker left behind, so the run can be retried at once', function () {
    Queue::fake();
    $run = stubRun($this->migration, [StepA::class, StepB::class]);
    $run->update(['status' => RunStatus::Running, 'heartbeat_at' => now()->subMinutes(30)]);
    $run->steps()->where('position', 0)->update(['status' => StepStatus::Running]);

    // The worker died holding the lock.
    Cache::lock('migration-run:'.$this->migration->id, 4 * 3600)->get();

    $this->runner->failStale();
    $this->runner->resume($run->fresh());

    expect($this->runner->execute($run->fresh()))->toBeTrue()
        ->and(StepLog::$ran)->toBe(['A', 'B'])
        ->and($run->fresh()->status)->toBe(RunStatus::Succeeded);
});

it('keeps the heartbeat going while a step is busy and stops once it is done', function () {
    $run = stubRun($this->migration, [SlowStep::class]);

    $this->runner->execute($run);

    expect(SlowStep::$beatDuringStep)->toBeTrue();

    // Outside a step there is nothing to keep alive.
    $before = $run->fresh()->heartbeat_at;
    $this->travel(1)->minutes();
    KeepAlive::tick();

    expect($run->fresh()->heartbeat_at->equalTo($before))->toBeTrue();
});

// ----- starting ---------------------------------------------------------------------

it('creates the steps of the pipeline and queues the run', function () {
    Queue::fake();
    $this->migration->update(['status' => MigrationStatus::Rehearsed]);

    $run = $this->runner->start($this->migration, RunType::Final, $this->migration->user_id, ['skip_drain' => true]);

    expect($run->steps()->pluck('step')->all())->toBe(Pipelines::final())
        ->and($run->steps()->pluck('position')->all())->toBe(range(0, count(Pipelines::final()) - 1))
        ->and($run->option('skip_drain'))->toBeTrue()
        ->and($this->migration->fresh()->status)->toBe(MigrationStatus::Finalizing);

    Queue::assertPushed(RunMigration::class, fn ($job) => $job->runId === $run->id);
});

it('allows each kind of run only in the right state', function (MigrationStatus $status, bool $goLive, array $allowed) {
    $this->migration->update(['status' => $status]);

    if ($goLive) {
        $this->migration->statePut('golive.started', true);
    }

    $actual = collect(RunType::cases())
        ->filter(fn (RunType $type) => $this->runner->blockedReason($this->migration, $type) === null)
        ->map(fn (RunType $type) => $type->value)
        ->values()
        ->all();

    expect($actual)->toBe($allowed);
})->with([
    'draft' => [MigrationStatus::Draft, false, ['rehearsal', 'discard']],
    'rehearsing' => [MigrationStatus::Rehearsing, false, ['rehearsal', 'discard']],
    'rehearsed' => [MigrationStatus::Rehearsed, false, ['rehearsal', 'final', 'discard']],
    'finalizing, before go-live' => [MigrationStatus::Finalizing, false, ['abort']],
    'finalizing, go-live started' => [MigrationStatus::Finalizing, true, ['rollback']],
    'cut over' => [MigrationStatus::CutOver, true, ['rollback', 'certificates', 'complete']],
    'rolled back' => [MigrationStatus::RolledBack, false, ['rehearsal', 'discard']],
    'completed' => [MigrationStatus::Completed, true, ['certificates']],
    'discarded' => [MigrationStatus::Discarded, false, []],
]);

it('refuses to start anything while another run is queued or working', function (RunStatus $status) {
    Queue::fake();
    $this->migration->update(['status' => MigrationStatus::Rehearsed]);
    stubRun($this->migration, [StepA::class])->update(['status' => $status]);

    expect(fn () => $this->runner->start($this->migration, RunType::Final))->toThrow(DomainException::class, 'Another run is in progress.');
})->with([RunStatus::Pending, RunStatus::Running]);

it('closes a failed run for good once another run starts', function () {
    Queue::fake();
    $this->migration->update(['status' => MigrationStatus::Finalizing]);

    StepLog::$failures = 1;
    $failed = stubRun($this->migration, [FlakyStep::class], RunType::Final);
    $this->runner->execute($failed);

    $this->runner->start($this->migration, RunType::Abort);

    expect($failed->fresh()->status)->toBe(RunStatus::Cancelled)
        ->and(fn () => $this->runner->resume($failed->fresh()))->toThrow(DomainException::class);
});

// ----- the order of the pipelines is the safety design ---------------------------------

it('never starts background work on the new site outside the go-live steps of the final cutover', function () {
    $processing = [
        S\StartTargetProcesses::class,
        S\EnableTargetScheduler::class,
        S\CreateTargetCronEntries::class,
        S\EnableTargetDeployHooks::class,
    ];

    foreach ([RunType::Rehearsal, RunType::Abort, RunType::Rollback, RunType::Certificates, RunType::Complete, RunType::Discard] as $type) {
        expect(array_intersect(Pipelines::for($type), $processing))->toBe([], "{$type->value} must not start background work");
    }

    expect(array_values(array_intersect(Pipelines::goLive(), $processing)))->toBe($processing);

    // Each of them refuses to run unless the old site is confirmed down.
    foreach ($processing as $step) {
        expect(app($step)->guards())->toContain(SourceIsDown::class);
    }
});

it('goes live only after the old site is down, its data is copied and verified, and the new site is tested', function () {
    $final = Pipelines::final();
    $at = fn (string $step) => array_search($step, $final, true);
    $goLive = $at(S\StartTargetProcesses::class);

    expect(array_slice($final, $goLive))->toBe(Pipelines::goLive());

    foreach ([S\TakeSourceDown::class, S\StopSourceProcesses::class, S\RemoveSourceCronEntries::class, S\FingerprintSource::class, S\ImportFinalDatabase::class, S\BringTargetUp::class, S\SmokeTestTarget::class] as $before) {
        expect($at($before))->toBeLessThan($goLive, class_basename($before).' must come before go-live');
    }

    // The new site is deployed and confirmed dormant before any downtime starts.
    expect($at(S\DeployTarget::class))->toBeLessThan($at(S\TakeSourceDown::class))
        ->and($at(S\CheckCommitsMatch::class))->toBeLessThan($at(S\TakeSourceDown::class))
        ->and($at(S\MakeTargetDormant::class))->toBeLessThan($at(S\TakeSourceDown::class))
        ->and(app(S\TakeSourceDown::class)->guards())->toContain(TargetIsDormant::class)
        // The old site's own work is stopped before its data is fingerprinted and copied.
        ->and($at(S\TakeSourceDown::class))->toBeLessThan($at(S\DrainSourceQueues::class))
        ->and($at(S\DrainSourceQueues::class))->toBeLessThan($at(S\StopSourceProcesses::class))
        ->and($at(S\RemoveSourceCronEntries::class))->toBeLessThan($at(S\FingerprintSource::class))
        ->and($at(S\FingerprintSource::class))->toBeLessThan($at(S\ImportFinalDatabase::class))
        ->and($at(S\ImportFinalDatabase::class))->toBeLessThan($at(S\BringTargetUp::class));
});

it('guards every step that destroys data on the new server', function () {
    expect(app(S\ImportTrialDatabase::class)->guards())->toContain(TargetNotLive::class, ServersDiffer::class, TargetQuiet::class)
        ->and(app(S\ImportFinalDatabase::class)->guards())->toContain(TargetNotLive::class, ServersDiffer::class, TargetQuiet::class, SourceIsDown::class)
        ->and(app(S\PurgeTargetRedis::class)->guards())->toContain(TargetNotLive::class)
        ->and(app(S\DeleteTargetResources::class)->guards())->toContain(TargetNotLive::class)
        ->and(app(S\BringTargetUp::class)->guards())->toContain(SourceIsDown::class, SourceUnchanged::class);
});

it('imports the trial copy before the first deploy and leaves the rehearsed site dormant', function () {
    $rehearsal = Pipelines::rehearsal();
    $at = fn (string $step) => array_search($step, $rehearsal, true);

    expect($at(S\CreateTargetDatabase::class))->toBeLessThan($at(S\CreateTargetSite::class))
        ->and($at(S\WriteEnvironment::class))->toBeLessThan($at(S\DeployTarget::class))
        ->and($at(S\PutTargetInMaintenance::class))->toBeLessThan($at(S\ImportTrialDatabase::class))
        ->and($at(S\ImportTrialDatabase::class))->toBeLessThan($at(S\DeployTarget::class))
        // Dormancy is enforced twice: as soon as the site exists, before it is given the
        // production .env or any data, and again at the end, after everything that could
        // have switched something on.
        ->and($at(S\MakeTargetDormant::class))->toBe($at(S\CreateTargetSite::class) + 1)
        ->and($at(S\MakeTargetDormant::class))->toBeLessThan($at(S\WriteEnvironment::class))
        ->and($at(S\MakeTargetDormant::class))->toBeLessThan($at(S\ImportTrialDatabase::class));

    $last = array_key_last(array_keys($rehearsal, S\MakeTargetDormant::class, true));
    $final = array_keys($rehearsal, S\MakeTargetDormant::class, true)[$last];

    expect(array_keys($rehearsal, S\MakeTargetDormant::class, true))->toHaveCount(2)
        ->and($final)->toBeGreaterThan($at(S\EnableServingIntegrations::class))
        ->and($final)->toBeGreaterThan($at(S\DeployTarget::class));
});

it('restores the old site in both abort and rollback, and saves the new data before rolling back', function () {
    expect(Pipelines::abort())->toContain(S\RestoreSource::class)
        ->and(Pipelines::rollback())->toContain(S\RestoreSource::class);

    $rollback = Pipelines::rollback();
    $at = fn (string $step) => array_search($step, $rollback, true);

    expect($rollback[0])->toBe(S\StopTargetGoLive::class)
        ->and($at(S\DumpTargetDatabase::class))->toBeLessThan($at(S\RestoreSource::class))
        ->and($at(S\PutTargetInMaintenance::class))->toBeLessThan($at(S\RestoreSource::class));
});

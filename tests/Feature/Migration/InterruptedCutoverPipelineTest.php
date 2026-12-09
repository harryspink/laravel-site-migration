<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\CreateTargetCronEntries;
use App\Migration\Steps\EnableTargetDeployHooks;
use App\Migration\Steps\EnableTargetScheduler;
use App\Migration\Steps\RemoveSourceCronEntries;
use App\Migration\Steps\StartTargetProcesses;
use App\Migration\Steps\TakeSourceDown;
use Illuminate\Support\Arr;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

/** Forge did what was asked, but the answer never arrived. */
function lostAnswer(string $method, Closure $path): Closure
{
    return fn (MigrationLab $lab) => $lab->forge->failNext($method, $path($lab), 504, ['message' => 'Gateway Timeout'], apply: true);
}

dataset('answers lost during go-live', [
    'creating the worker process' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetServerPath().'/background-processes'), StartTargetProcesses::class],
    'enabling Horizon' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/integrations/horizon'), StartTargetProcesses::class],
    'enabling Pulse' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/integrations/pulse'), StartTargetProcesses::class],
    'enabling the scheduler' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/integrations/laravel-scheduler'), EnableTargetScheduler::class],
    'creating the cron entry' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/scheduled-jobs'), CreateTargetCronEntries::class],
    'turning on push-to-deploy' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/deployments/push-to-deploy'), EnableTargetDeployHooks::class],
    'copying the deployment webhook' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/webhooks'), EnableTargetDeployHooks::class],
    'creating the heartbeat' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->targetSitePath().'/heartbeats'), EnableTargetDeployHooks::class],
]);

test('a go-live interrupted by a lost answer finishes on retry with exactly one of everything', function (Closure $fault, string $failingStep) {
    $lab = $this->lab = MigrationLab::rehearsed(['full' => true]);
    $forge = $lab->forge;
    $site = $lab->targetSiteId();

    $fault($lab);

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    expect($run->steps()->where('status', StepStatus::Failed)->pluck('step')->all())->toBe([$failingStep])
        ->and($lab->migration->status)->toBe(MigrationStatus::Finalizing)
        ->and($lab->migration->stateGet('golive.started'))->toBeTrue()
        ->and($lab->sourceApp()->down)->toBeTrue();

    $resumed = $lab->timeline->mark();

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    $count = fn (string $command) => $forge->processesOf($site)->where('command', $command)->count();

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        // One worker, one Horizon, one Pulse; never two sets working the same queues.
        ->and($forge->processesOf($site)->pluck('command')->sort()->values()->all())->toBe([
            'php8.4 artisan horizon',
            'php8.4 artisan inertia:start-ssr',
            'php8.4 artisan octane:start --server=swoole --port=8000',
            'php8.4 artisan pulse:check',
            'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
            'php8.4 artisan reverb:start --host=ws.'.FakeForge::DOMAIN.' --port=8080',
        ])
        ->and($count('php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90'))->toBe(1)
        // One scheduler, one copy of the cron entry; no report sent twice.
        ->and($forge->jobsOf($site)->pluck('command')->sort()->values()->all())->toBe([
            'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan reports:send --daily',
            'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan schedule:run',
        ])
        ->and(array_column($lab->targetSite()['webhooks'], 'url'))->toBe(['https://hooks.example.com/deployed'])
        ->and(array_column($lab->targetSite()['heartbeats'], 'name'))->toBe(['Nightly reports'])
        ->and($lab->targetSite()['quick_deploy'])->toBeTrue()
        ->and($forge->integrationEnabled($site, 'laravel-scheduler'))->toBeTrue()
        ->and($forge->integrationEnabled($site, 'horizon'))->toBeTrue()
        ->and($forge->integrationEnabled($site, 'pulse'))->toBeTrue();

    // No go-live request was sent a second time…
    $sent = collect($lab->timeline->where($lab->goLiveRequest()))->map(fn (array $event) => $event['method'].' '.$event['path']);

    expect($sent->duplicates()->all())->toBe([])
        // …the old site stayed down and untouched while this was sorted out…
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($forge->writeLines($lab->sourceServerPath().'*', $resumed))->toBe([])
        // …and the data was not copied again over a site that had started working.
        ->and($lab->servers->pipelines('pipeline.copy', $resumed))->toBe([])
        ->and($lab->target->sql($resumed))->toBe([]);
})->with('answers lost during go-live');

dataset('answers lost while taking the old site down', [
    'turning off push-to-deploy' => [lostAnswer('DELETE', fn (MigrationLab $lab) => $lab->forge->sourceSitePath().'/deployments/push-to-deploy'), TakeSourceDown::class],
    'enabling maintenance mode' => [lostAnswer('POST', fn (MigrationLab $lab) => $lab->forge->sourceSitePath().'/integrations/laravel-maintenance'), TakeSourceDown::class],
    'removing the cron entry' => [lostAnswer('DELETE', fn (MigrationLab $lab) => $lab->forge->sourceSitePath().'/scheduled-jobs/'.FakeForge::CRON_JOB), RemoveSourceCronEntries::class],
]);

test('whatever a retried cutover changed on the old site is still put back by a rollback', function (Closure $fault, string $failingStep) {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();

    $fault($lab);

    $final = $lab->timeline->mark();

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    expect($run->steps()->where('status', StepStatus::Failed)->pluck('step')->all())->toBe([$failingStep])
        // Nothing went live and no data was copied while the old site's state was uncertain.
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($lab->servers->pipelines('pipeline.copy', $final))->toBe([])
        ->and($lab->target->sql($final))->toBe([]);

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->sourceSite()['quick_deploy'])->toBeFalse()
        ->and($forge->jobs)->not->toHaveKey(FakeForge::CRON_JOB)
        // The record of what to put back survived the interruption.
        ->and($lab->migration->stateGet('window.push_to_deploy'))->toBeTrue()
        ->and($lab->migration->stateGet('window.removed_jobs'))->toHaveCount(1)
        ->and($lab->migration->stateGet('window.stopped_processes'))->toEqualCanonicalizing([FakeForge::WORKER_PROCESS, FakeForge::HORIZON_PROCESS]);

    $lab->succeed(RunType::Rollback);

    $after = $lab->sourceState();
    $withoutIds = fn (array $entries) => collect($entries)->map(fn (array $entry) => Arr::except($entry, ['id', 'created_at', 'updated_at']))->sortBy('command')->values()->all();

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and($withoutIds($after['forge cron entries']))->toBe($withoutIds($sourceBefore['forge cron entries']))
        ->and($after['forge cron entries'])->toHaveCount(3);
})->with('answers lost while taking the old site down');

test('an abort interrupted while it restores the old site finishes on retry without doubling its cron entry', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();

    // The cutover stops in the window…
    $lab->servers->failNext('pipeline.copy', 'ERROR 2013 (HY000): Lost connection to MySQL server during query', 1);
    $lab->assertRun($lab->start(RunType::Final), RunStatus::Failed);

    // …and the abort loses the answer to recreating the cron entry.
    $forge->failNext('POST', $forge->sourceSitePath().'/scheduled-jobs', 504, ['message' => 'Gateway Timeout'], apply: true);

    $abort = $lab->start(RunType::Abort);

    $lab->assertRun($abort, RunStatus::Failed);

    // Half restored is still "in the window": the record of what to put back is kept.
    expect($lab->migration->status)->toBe(MigrationStatus::Finalizing)
        ->and($lab->migration->stateGet('window.removed_jobs'))->toHaveCount(1)
        ->and($lab->sourceApp()->down)->toBeTrue();

    $abort = $lab->resume($abort);

    $lab->assertRun($abort, RunStatus::Succeeded);

    $after = $lab->sourceState();
    $withoutIds = fn (array $entries) => collect($entries)->map(fn (array $entry) => Arr::except($entry, ['id', 'created_at', 'updated_at']))->sortBy('command')->values()->all();

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($forge->jobsOf(FakeForge::SOURCE_SITE)->where('name', 'Nightly reports'))->toHaveCount(1)
        ->and($withoutIds($after['forge cron entries']))->toBe($withoutIds($sourceBefore['forge cron entries']))
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($lab->migration->stateGet('window'))->toBeNull()
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT);
});

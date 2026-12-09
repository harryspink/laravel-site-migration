<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\EnableTargetScheduler;
use Illuminate\Support\Arr;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

/** Cron entries without what changes when one is recreated. */
function cronEntriesWithoutIds(array $entries): array
{
    return collect($entries)->map(fn (array $entry) => Arr::except($entry, ['id', 'created_at', 'updated_at']))->sortBy('command')->values()->all();
}

test('rolling back a cutover stops the new site, keeps a copy of its data and brings the old site back', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;

    $sourceBefore = $lab->sourceState();
    $bystandersBefore = $lab->bystanders();

    $lab->succeed(RunType::Final);

    $source = $forge->sourceSitePath();
    $target = $lab->targetSitePath();
    $site = $lab->targetSiteId();

    // The new site has been live for a while: it took orders the old database has never seen.
    $this->travel(3)->hours();
    $lab->target->databases[FakeForge::DATABASE]['tables']['orders'] = ['rows' => 48377, 'checksum' => '4100000001'];
    $lab->target->databases[FakeForge::DATABASE]['tables']['order_items'] = ['rows' => 132366, 'checksum' => '4100000002'];
    $liveData = $lab->target->databases[FakeForge::DATABASE];
    $oldData = $lab->source->databases;

    $live = $lab->targetActivity();

    expect($live['integrations switched on'])->toEqualCanonicalizing(['laravel-scheduler', 'horizon'])
        ->and($live['cron entries'])->toHaveCount(2)
        ->and($live['background processes'])->toHaveCount(2)
        ->and($live['push to deploy'])->toBeTrue()
        ->and($live['deployment webhooks'])->toHaveCount(1);

    $rollback = $lab->timeline->mark();

    $run = $lab->succeed(RunType::Rollback);

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        ->and($lab->migration->cut_over_at)->toBeNull()
        ->and($run->steps()->get()->map(fn ($step) => $step->status->value)->unique()->values()->all())->toBe(['done']);

    // ---- everything that went live on the new site is off ----------------
    expect($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($forge->requests('DELETE', $target.'/integrations/laravel-scheduler', $rollback))->toHaveCount(1)
        ->and($forge->requests('DELETE', $target.'/integrations/horizon', $rollback))->toHaveCount(1)
        ->and($forge->requests('DELETE', $target.'/deployments/push-to-deploy', $rollback))->toHaveCount(1)
        ->and($forge->requests('DELETE', $target.'/webhooks/*', $rollback))->toHaveCount(1)
        ->and($forge->requests('DELETE', $lab->targetServerPath().'/background-processes/*', $rollback)->where('status', 202)->count())->toBeGreaterThanOrEqual(1)
        ->and($forge->requests('DELETE', $target.'/scheduled-jobs/*', $rollback)->where('status', 202)->count())->toBeGreaterThanOrEqual(1)
        ->and($lab->timeline->where($lab->goLiveRequest(), $rollback))->toBe([])
        // The new site is closed, and keeps its data.
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($forge->integrationEnabled($site, 'laravel-maintenance'))->toBeTrue()
        ->and($lab->target->databases[FakeForge::DATABASE])->toBe($liveData)
        ->and($lab->migration->stateGet('golive'))->toBeNull();

    // ---- a copy of the new database was saved on the new server ---------
    $dumps = $lab->target->scripts('mysql.dump-to-file', $rollback);
    $file = $lab->migration->stateGet('rollback.dump');

    expect($dumps)->toHaveCount(1)
        ->and($dumps[0]['user'])->toBe('forge')
        ->and($dumps[0]['exit'])->toBe(0)
        ->and($dumps[0]['script'])->toContain('mysqldump ')
        ->and($dumps[0]['script'])->toContain("'".FakeForge::DATABASE."'")
        ->and($dumps[0]['script'])->toContain('umask 077')
        ->and($file)->toMatch('#^~/forge-migrator/'.FakeForge::DATABASE.'-\d{8}-\d{6}\.sql\.gz$#')
        ->and($dumps[0]['script'])->toContain('"$HOME/'.substr($file, 2).'"')
        // What is in the file is the new site's data, late orders included.
        ->and($lab->target->home['forge'][substr($file, 2)])->toBe(['database' => FakeForge::DATABASE, 'tables' => $liveData['tables']])
        ->and($lab->credentialFilesLeftOn($lab->target))->toBe([])
        ->and($lab->credentialFilesLeftOn($lab->source))->toBe([]);

    // ---- the old site is as it was before the cutover --------------------
    $after = $lab->sourceState();

    expect($lab->sourceApp()->down)->toBeFalse()
        ->and($lab->probe->status(FakeForge::SOURCE_IP, FakeForge::DOMAIN, '/', true))->toBe(200)
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and(cronEntriesWithoutIds($after['forge cron entries']))->toBe(cronEntriesWithoutIds($sourceBefore['forge cron entries']))
        ->and($after['forge cron entries'])->toHaveCount(3)
        ->and(Arr::except($after['application'], ['queues']))->toBe(Arr::except($sourceBefore['application'], ['queues']))
        // Its database was not touched: the tool never copies data back.
        ->and($lab->source->databases)->toBe($oldData)
        ->and($lab->source->sql($rollback))->toBe([])
        ->and($lab->source->scripts('pipeline', $rollback))->toBe([])
        ->and($lab->servers->pipelines('pipeline.copy', $rollback))->toBe([])
        ->and($lab->migration->stateGet('window'))->toBeNull();

    expect($forge->writeLines($lab->sourceServerPath().'*', $rollback))->toEqualCanonicalizing([
        'POST '.$source.'/scheduled-jobs',
        'POST '.$lab->sourceServerPath().'/background-processes/'.FakeForge::WORKER_PROCESS.'/actions',
        'POST '.$lab->sourceServerPath().'/background-processes/'.FakeForge::HORIZON_PROCESS.'/actions',
        'POST '.$source.'/deployments/push-to-deploy',
        'DELETE '.$source.'/integrations/laravel-maintenance',
    ])
        ->and($forge->requests('POST', $lab->sourceServerPath().'/background-processes/*/actions', $rollback)->pluck('body')->all())->toBe([['action' => 'start'], ['action' => 'start']]);

    // ---- in a safe order -------------------------------------------------
    $at = fn (Closure $event, string $what) => $lab->when($event, $what, $rollback);

    $lastStopped = $lab->timeline->last(fn (array $event) => $event['channel'] === 'forge' && $event['method'] === 'DELETE' && str_starts_with($event['path'], $lab->targetServerPath()), $rollback);
    $closed = $at($lab->forge('POST', $target.'/integrations/laravel-maintenance'), 'the new site put in maintenance mode');
    $dumped = $at($lab->ssh($lab->target, 'mysql.dump-to-file'), 'the dump of the new database');
    $firstRestored = $at(fn (array $event) => $event['channel'] === 'forge' && $event['method'] !== 'GET' && str_starts_with($event['path'], $lab->sourceServerPath()), 'the first change to the old site');
    $reopened = $at($lab->forge('DELETE', $source.'/integrations/laravel-maintenance'), 'the old site taken out of maintenance mode');

    // The new site stops working and serving before its data is saved, and all of that before the old site does anything.
    expect($lastStopped)->toBeLessThan($closed)
        ->and($closed)->toBeLessThan($dumped)
        ->and($dumped)->toBeLessThan($firstRestored)
        ->and($firstRestored)->toBeLessThanOrEqual($reopened);

    expect($lab->bystanders())->toBe($bystandersBefore);
});

test('after a rollback the site can be rehearsed and cut over again', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $forge = $lab->forge;
    $site = $lab->targetSiteId();
    $database = $lab->migration->stateGet('target.database_id');

    // Orders taken by the new site, which the old database never saw…
    $lab->target->databases[FakeForge::DATABASE]['tables']['orders'] = ['rows' => 48377, 'checksum' => '4100000001'];

    $lab->succeed(RunType::Rollback);

    // …and orders taken by the old site after it came back.
    $lab->source->databases[FakeForge::DATABASE]['tables']['orders'] = ['rows' => 48250, 'checksum' => '4200000002'];

    $again = $lab->timeline->mark();

    $lab->succeed(RunType::Rehearsal);

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($lab->targetSiteId())->toBe($site)
        ->and($lab->migration->stateGet('target.database_id'))->toBe($database)
        ->and($forge->requests('POST', $lab->targetServerPath().'/sites', $again)->all())->toBe([])
        ->and($forge->requests('POST', $lab->targetServerPath().'/database/*', $again)->all())->toBe([])
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest(), $again))->toBe([])
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($forge->writeLines($lab->sourceServerPath().'*', $again))->toBe([]);

    $final = $lab->timeline->mark();

    $lab->succeed(RunType::Final);

    $confirmedDown = $lab->when($lab->probed(FakeForge::SOURCE_IP, 503), 'the old site confirmed down', $final);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->target->tables(FakeForge::DATABASE)['orders'])->toBe(['rows' => 48250, 'checksum' => '4200000002'])
        ->and($lab->timeline->first($lab->goLiveRequest(), $again))->toBeGreaterThan($confirmedDown)
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($forge->jobsOf($site))->toHaveCount(2)
        ->and($forge->processesOf($site))->toHaveCount(2)
        ->and($lab->targetSite()['quick_deploy'])->toBeTrue()
        ->and($lab->targetSite()['webhooks'])->toHaveCount(1)
        ->and($forge->jobsOf(FakeForge::SOURCE_SITE)->pluck('name')->all())->toBe(['Laravel Scheduler']);
});

test('a cutover that fails part of the way into go-live cannot be aborted, only rolled back', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();

    // Forge refuses to enable the scheduler; by then the workers and Horizon are already running.
    $forge->failNext('POST', $lab->targetSitePath().'/integrations/laravel-scheduler', 500);

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    expect($lab->step($run, EnableTargetScheduler::class)->status)->toBe(StepStatus::Failed)
        ->and($lab->migration->status)->toBe(MigrationStatus::Finalizing)
        ->and($lab->migration->stateGet('golive.started'))->toBeTrue()
        ->and($forge->integrationEnabled($lab->targetSiteId(), 'horizon'))->toBeTrue()
        ->and($forge->processesOf($lab->targetSiteId()))->toHaveCount(2)
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($lab->sourceApp()->down)->toBeTrue();

    // Abort would bring the old site up next to a new site that is already working.
    $before = $lab->timeline->mark();

    expect(fn () => $lab->start(RunType::Abort))->toThrow(DomainException::class, 'use Roll back instead')
        ->and(fn () => $lab->start(RunType::Rehearsal))->toThrow(DomainException::class)
        ->and(fn () => $lab->start(RunType::Discard))->toThrow(DomainException::class)
        ->and($lab->timeline->where(fn (array $event) => true, $before))->toBe([])
        ->and($run->fresh()->status)->toBe(RunStatus::Failed);

    $rollback = $lab->timeline->mark();

    $lab->succeed(RunType::Rollback);

    $after = $lab->sourceState();

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        ->and($run->fresh()->status)->toBe(RunStatus::Cancelled)
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($lab->target->scripts('mysql.dump-to-file', $rollback))->toHaveCount(1)
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and(cronEntriesWithoutIds($after['forge cron entries']))->toBe(cronEntriesWithoutIds($sourceBefore['forge cron entries']))
        ->and($lab->migration->stateGet('golive'))->toBeNull()
        ->and($lab->migration->stateGet('window'))->toBeNull();
});

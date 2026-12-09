<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\BringTargetUp;
use App\Migration\Steps\CheckCutoverReadiness;
use App\Migration\Steps\DrainSourceQueues;
use App\Migration\Steps\ImportFinalDatabase;
use App\Migration\Steps\PurgeTargetRedis;
use App\Migration\Steps\WriteEnvironment;
use Illuminate\Support\Arr;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

test('the final cutover takes the old site down, copies the data, and only then lets the new site work', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $timeline = $lab->timeline;

    $source = $forge->sourceSitePath();
    $target = $lab->targetSitePath();
    $bystandersBefore = $lab->bystanders();
    $sourceData = $lab->source->databases;
    $final = $timeline->mark();

    // Orders keep coming in until the old site goes down; the rehearsal copy is stale by now.
    $lab->source->databases[FakeForge::DATABASE]['tables']['orders'] = ['rows' => 48290, 'checksum' => '1777000111'];
    $lab->source->databases[FakeForge::DATABASE]['tables']['order_items'] = ['rows' => 132101, 'checksum' => '1777000222'];
    $sourceData = $lab->source->databases;

    $run = $lab->succeed(RunType::Final);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->migration->cut_over_at)->not->toBeNull()
        ->and($run->steps()->whereNotIn('status', [StepStatus::Done, StepStatus::Skipped])->count())->toBe(0);

    // ---- the order of events --------------------------------------------
    $at = fn (Closure $event, string $what, int $from = 0) => $lab->when($event, $what, max($from, $final));

    // 1. The new site is deployed, dormant and closed while the old one still serves.
    $deployed = $at($lab->forge('POST', $target.'/deployments'), 'the new site deployed');
    $targetClosed = $at($lab->forge('POST', $target.'/integrations/laravel-maintenance'), 'the new site put in maintenance mode');

    // 2. The old site goes down, and is seen to be down.
    $pushOff = $at($lab->forge('DELETE', $source.'/deployments/push-to-deploy'), 'push-to-deploy turned off on the old site');
    $sourceDown = $at($lab->forge('POST', $source.'/integrations/laravel-maintenance', fn (array $body) => $body === ['status' => 503]), 'the old site put in maintenance mode');
    $confirmedDown = $at($lab->probed(FakeForge::SOURCE_IP, 503), 'a request to the old site answering 503', $sourceDown);

    // 3. Its work is finished off and stopped.
    $drained = $at($lab->ssh($lab->source, 'app.artisan', '--stop-when-empty'), 'the old queues drained');
    $workerStopped = $at($lab->forge('POST', $lab->sourceServerPath().'/background-processes/'.FakeForge::WORKER_PROCESS.'/actions', fn (array $body) => $body === ['action' => 'stop']), 'the old worker stopped');
    $horizonStopped = $at($lab->forge('POST', $lab->sourceServerPath().'/background-processes/'.FakeForge::HORIZON_PROCESS.'/actions', fn (array $body) => $body === ['action' => 'stop']), 'the old Horizon stopped');
    $cronRemoved = $at($lab->forge('DELETE', $source.'/scheduled-jobs/'.FakeForge::CRON_JOB), 'the old cron entry removed');

    // 4. The data is copied.
    $copied = $at($lab->pipeline('pipeline.copy'), 'the final database copy');

    // 5. The new site opens.
    $targetOpened = $at($lab->forge('DELETE', $target.'/integrations/laravel-maintenance'), 'the new site taken out of maintenance mode');
    $targetAnswers = $at($lab->probed(FakeForge::TARGET_IP, 200), 'a request to the new site answering 200', $targetOpened);

    // 6. Go-live.
    $worker = $at($lab->forge('POST', $lab->targetServerPath().'/background-processes'), 'the worker process created on the new server');
    $horizon = $at($lab->forge('POST', $target.'/integrations/horizon'), 'Horizon enabled on the new site');
    $scheduler = $at($lab->forge('POST', $target.'/integrations/laravel-scheduler'), 'the scheduler enabled on the new site');
    $cron = $at($lab->forge('POST', $target.'/scheduled-jobs'), 'the cron entry created on the new site');
    $pushOn = $at($lab->forge('POST', $target.'/deployments/push-to-deploy'), 'push-to-deploy turned on for the new site');
    $webhook = $at($lab->forge('POST', $target.'/webhooks'), 'the deployment webhook copied');

    expect($deployed)->toBeLessThan($sourceDown)
        ->and($targetClosed)->toBeLessThan($sourceDown)
        ->and($pushOff)->toBeLessThan($sourceDown)
        ->and($sourceDown)->toBeLessThan($confirmedDown);

    foreach (compact('drained', 'workerStopped', 'horizonStopped', 'cronRemoved') as $what => $position) {
        expect($position)->toBeGreaterThan($confirmedDown, "{$what} happened before the old site was confirmed down")
            ->and($position)->toBeLessThan($copied, "{$what} happened after the copy");
    }

    expect($copied)->toBeLessThan($targetOpened)
        ->and($targetOpened)->toBeLessThan($targetAnswers);

    foreach (compact('worker', 'horizon', 'scheduler', 'cron', 'pushOn', 'webhook') as $what => $position) {
        expect($position)->toBeGreaterThan($targetAnswers, "{$what} happened before the new site was up and checked");
    }

    // Nothing of go-live was asked for at any earlier moment, in this run or in the rehearsal.
    expect($timeline->first($lab->goLiveRequest()))->toBeGreaterThan($targetAnswers)
        ->and($timeline->first($lab->goLiveRequest()))->toBeGreaterThan($confirmedDown);

    // The old site answered 503 to every request from the moment it went down…
    $probes = collect($timeline->where(fn (array $event) => $event['channel'] === 'probe' && $event['ip'] === FakeForge::SOURCE_IP, $sourceDown));

    expect($probes->pluck('status')->unique()->values()->all())->toBe([503])
        // …and was looked at again right before each thing that went live.
        ->and($probes->filter(fn (array $event) => $event['seq'] > $targetAnswers && $event['seq'] < $worker)->count())->toBeGreaterThanOrEqual(1)
        ->and($probes->filter(fn (array $event) => $event['seq'] > $horizon && $event['seq'] < $scheduler)->count())->toBeGreaterThanOrEqual(1)
        ->and($probes->filter(fn (array $event) => $event['seq'] > $scheduler && $event['seq'] < $cron)->count())->toBeGreaterThanOrEqual(1)
        ->and($probes->filter(fn (array $event) => $event['seq'] > $cron && $event['seq'] < $pushOn)->count())->toBeGreaterThanOrEqual(1);

    // While it was still up, the old site was never touched.
    expect($forge->writes($source.'*', $final)->first()['seq'])->toBe($pushOff)
        ->and($forge->writes($lab->sourceServerPath().'*', $final)->first()['seq'])->toBe($pushOff);

    // ---- the data --------------------------------------------------------
    // One copy, taken after the old site stopped, identical on both sides.
    expect($lab->servers->pipelines('pipeline.copy', $final))->toHaveCount(1)
        ->and($lab->source->databases)->toBe($sourceData)
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        ->and($lab->target->tables(FakeForge::DATABASE)['orders']['rows'])->toBe(48290)
        ->and($lab->migration->stateGet('target.import.rows'))->toBe(array_sum(array_column($lab->source->tables(FakeForge::DATABASE), 'rows')))
        ->and($lab->source->sql($final))->each->toMatch('/^(SELECT|SHOW|CHECKSUM TABLE) /')
        ->and($lab->credentialFilesLeftOn($lab->source))->toBe([])
        ->and($lab->credentialFilesLeftOn($lab->target))->toBe([]);

    // The old queues were worked off before the copy.
    expect($lab->sourceApp()->queues['redis']['default']['ready'])->toBe(0)
        ->and($lab->sourceApp()->queues['redis']['emails']['ready'])->toBe(0);

    // ---- the new site is live -------------------------------------------
    $site = $lab->targetSite();
    $app = '/home/forge/'.FakeForge::DOMAIN;

    expect($lab->targetApp()->down)->toBeFalse()
        ->and($lab->targetApp()->commit)->toBe($lab->sourceApp()->commit)
        ->and($lab->targetApp()->databaseError())->toBeNull()
        ->and(array_keys(MigrationLab::changedEnvLines($lab->sourceSite()['env'], $site['env'])))->each->toBeIn(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'])
        ->and($site['script']['content'])->toBe($lab->sourceSite()['script']['content'])
        ->and($forge->integrationEnabled($site['id'], 'laravel-scheduler'))->toBeTrue()
        ->and($forge->integrationEnabled($site['id'], 'horizon'))->toBeTrue()
        ->and($forge->integrationEnabled($site['id'], 'pulse'))->toBeFalse()
        ->and($site['quick_deploy'])->toBeTrue()
        ->and(array_column($site['webhooks'], 'url'))->toBe(['https://hooks.example.com/deployed']);

    expect($forge->requests('POST', $lab->targetServerPath().'/background-processes')->pluck('body')->all())->toBe([[
        'name' => 'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
        'site_id' => $site['id'],
        'command' => 'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
        'user' => 'forge',
        'directory' => $app,
        'processes' => 2,
        'startsecs' => 1,
        'stopwaitsecs' => 95,
        'stopsignal' => 'SIGTERM',
    ]]);

    expect($forge->requests('POST', $target.'/scheduled-jobs')->pluck('body')->all())->toBe([[
        'name' => 'Nightly reports',
        'command' => "php8.4 {$app}/artisan reports:send --daily",
        'user' => 'forge',
        'frequency' => 'custom',
        'cron' => '30 2 * * *',
    ]]);

    expect($forge->processesOf($site['id'])->pluck('command')->all())->toEqualCanonicalizing([
        'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
        'php8.4 artisan horizon',
    ])
        ->and($forge->jobsOf($site['id'])->pluck('command')->all())->toEqualCanonicalizing([
            "php8.4 {$app}/artisan schedule:run",
            "php8.4 {$app}/artisan reports:send --daily",
        ]);

    // Each go-live request was sent once.
    expect(collect($timeline->where($lab->goLiveRequest()))->map(fn (array $event) => $event['method'].' '.$event['path'])->all())->toBe([
        'POST '.$lab->targetServerPath().'/background-processes',
        'POST '.$target.'/integrations/horizon',
        'POST '.$target.'/integrations/laravel-scheduler',
        'POST '.$target.'/scheduled-jobs',
        'POST '.$target.'/deployments/push-to-deploy',
        'POST '.$target.'/webhooks',
    ]);

    // ---- the old site stays down, with nothing left running -------------
    $old = $lab->sourceSite();

    expect($lab->sourceApp()->down)->toBeTrue()
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-maintenance'))->toBeTrue()
        ->and($old['quick_deploy'])->toBeFalse()
        ->and($forge->processes[FakeForge::WORKER_PROCESS]['status'])->toBe('stopped')
        ->and($forge->processes[FakeForge::HORIZON_PROCESS]['status'])->toBe('stopped')
        ->and($forge->jobs)->not->toHaveKey(FakeForge::CRON_JOB)
        // Only what the window is known to change was changed there.
        ->and($forge->writeLines($lab->sourceServerPath().'*', $final))->toBe([
            'DELETE '.$source.'/deployments/push-to-deploy',
            'POST '.$source.'/integrations/laravel-maintenance',
            'POST '.$lab->sourceServerPath().'/background-processes/'.FakeForge::WORKER_PROCESS.'/actions',
            'POST '.$lab->sourceServerPath().'/background-processes/'.FakeForge::HORIZON_PROCESS.'/actions',
            'DELETE '.$source.'/scheduled-jobs/'.FakeForge::CRON_JOB,
        ])
        // The old site's .env, deployment script and database were left as they were.
        ->and($old['env'])->toBe(FakeForge::sourceEnv())
        ->and($lab->sourceApp()->env)->toBe(FakeForge::sourceEnv());

    // What the window changed is on record, so it can be put back.
    expect($lab->migration->stateGet('window.push_to_deploy'))->toBeTrue()
        ->and($lab->migration->stateGet('window.maintenance'))->toBeTrue()
        ->and($lab->migration->stateGet('window.stopped_processes'))->toEqualCanonicalizing([FakeForge::WORKER_PROCESS, FakeForge::HORIZON_PROCESS])
        ->and($lab->migration->stateGet('window.removed_jobs'))->toBe([[
            'name' => 'Nightly reports',
            'command' => "php8.4 {$app}/artisan reports:send --daily",
            'user' => 'forge',
            'frequency' => 'custom',
            'cron' => '30 2 * * *',
        ]])
        ->and($lab->migration->stateGet('golive.started'))->toBeTrue();

    // ---- and nobody else's site noticed ---------------------------------
    expect($lab->bystanders())->toBe($bystandersBefore)
        ->and($forge->requests(null, '*/sites/'.FakeForge::OTHER_SITE.'*')->all())->toBe([])
        ->and($forge->requests(null, '*/background-processes/'.FakeForge::OTHER_PROCESS.'*')->all())->toBe([]);

    // A site that has been cut over cannot be rehearsed, cut over again or discarded.
    foreach ([RunType::Rehearsal, RunType::Final, RunType::Abort, RunType::Discard] as $type) {
        expect(fn () => $lab->start($type))->toThrow(DomainException::class);
    }

    expect($lab->migration->runs()->count())->toBe(2);
});

/** Something still writes to the old database after it was fingerprinted. */
dataset('late writes', [
    'while the database is being copied' => [
        fn (MigrationLab $lab, Closure $write) => $lab->servers->after('pipeline.copy', $write),
        ImportFinalDatabase::class,
    ],
    'after the copy, before the new site opens' => [
        fn (MigrationLab $lab, Closure $write) => $lab->servers->after('redis.purge', $write),
        BringTargetUp::class,
    ],
]);

test('a cutover stops when the old database changes after it was fingerprinted, and Abort puts the old site back', function (Closure $arrange, string $failingStep) {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $source = $forge->sourceSitePath();

    $sourceBefore = $lab->sourceState();
    $bystandersBefore = $lab->bystanders();
    $final = $lab->timeline->mark();

    // A forgotten script on another machine inserts an order, once.
    $written = false;
    $arrange($lab, function () use ($lab, &$written) {
        if (! $written) {
            $lab->source->databases[FakeForge::DATABASE]['tables']['orders'] = ['rows' => 48212, 'checksum' => '2000000001'];
            $written = true;
        }
    });

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    $failed = $run->steps()->where('status', StepStatus::Failed)->get();

    expect($written)->toBeTrue()
        ->and($failed->pluck('step')->all())->toBe([$failingStep])
        ->and($failed[0]->error)->toContain('orders')
        ->and($failed[0]->error)->toContain('changed')
        ->and($lab->migration->status)->toBe(MigrationStatus::Finalizing)
        ->and($run->steps()->where('position', '>', $failed[0]->position)->get()->map(fn ($step) => $step->status->value)->unique()->values()->all())->toBe(['pending']);

    // The new site did not open and nothing on it went live.
    expect($lab->migration->stateGet('golive.started'))->toBeNull()
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($forge->integrationEnabled($lab->targetSiteId(), 'laravel-maintenance'))->toBeTrue()
        ->and($lab->probe->status(FakeForge::TARGET_IP, FakeForge::DOMAIN, '/', true))->toBe(503)
        ->and($forge->requests('DELETE', $lab->targetSitePath().'/integrations/laravel-maintenance', $final)->all())->toBe([])
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([]);

    // The old site is still down, waiting for a decision. It has not gone live, so it cannot be rolled back, only aborted.
    expect($lab->sourceApp()->down)->toBeTrue()
        ->and(fn () => $lab->start(RunType::Rollback))->toThrow(DomainException::class);

    // ---- Abort -----------------------------------------------------------
    $aborting = $lab->timeline->mark();

    $abort = $lab->succeed(RunType::Abort);

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($run->fresh()->status)->toBe(RunStatus::Cancelled)
        ->and($abort->steps()->get()->map(fn ($step) => $step->status->value)->all())->toBe(['done', 'done']);

    // Everything the window changed on the old site was put back.
    expect($forge->writeLines($lab->sourceServerPath().'*', $aborting))->toEqualCanonicalizing([
        'POST '.$source.'/scheduled-jobs',
        'POST '.$lab->sourceServerPath().'/background-processes/'.FakeForge::WORKER_PROCESS.'/actions',
        'POST '.$lab->sourceServerPath().'/background-processes/'.FakeForge::HORIZON_PROCESS.'/actions',
        'POST '.$source.'/deployments/push-to-deploy',
        'DELETE '.$source.'/integrations/laravel-maintenance',
    ])
        ->and($forge->requests('POST', $lab->sourceServerPath().'/background-processes/*/actions', $aborting)->pluck('body')->all())->toBe([['action' => 'start'], ['action' => 'start']])
        ->and($forge->requests('POST', $source.'/scheduled-jobs', $aborting)->pluck('body')->all())->toBe([[
            'name' => 'Nightly reports',
            'command' => 'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan reports:send --daily',
            'user' => 'forge',
            'frequency' => 'custom',
            'cron' => '30 2 * * *',
        ]]);

    $after = $lab->sourceState();
    $withoutIds = fn (array $entries) => collect($entries)->map(fn (array $entry) => Arr::except($entry, ['id', 'created_at', 'updated_at']))->sortBy('command')->values()->all();

    expect($lab->sourceApp()->down)->toBeFalse()
        ->and($lab->probe->status(FakeForge::SOURCE_IP, FakeForge::DOMAIN, '/', true))->toBe(200)
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-maintenance'))->toBeFalse()
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and($withoutIds($after['forge cron entries']))->toBe($withoutIds($sourceBefore['forge cron entries']))
        ->and($after['forge cron entries'])->toHaveCount(3)
        // (The queued jobs were worked off during the window; that is not undone.)
        ->and(Arr::except($after['application'], ['queues']))->toBe(Arr::except($sourceBefore['application'], ['queues']))
        ->and(Arr::except($after, ['forge cron entries', 'mysql databases', 'application']))->toBe(Arr::except($sourceBefore, ['forge cron entries', 'mysql databases', 'application']))
        // Its data is its own: with the one late order, and nothing brought back from the new server.
        ->and($lab->source->tables(FakeForge::DATABASE)['orders'])->toBe(['rows' => 48212, 'checksum' => '2000000001'])
        ->and($lab->source->sql($final))->each->toMatch('/^(SELECT|SHOW|CHECKSUM TABLE) /')
        ->and($lab->migration->stateGet('window'))->toBeNull()
        ->and($lab->migration->source_alert)->toBeNull();

    // The new site is browsable again and exactly as dormant as after a rehearsal.
    expect($lab->targetApp()->down)->toBeFalse()
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($lab->bystanders())->toBe($bystandersBefore);

    // ---- and the cutover can simply be run again ---------------------------
    $again = $lab->timeline->mark();

    $lab->succeed(RunType::Final);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->servers->pipelines('pipeline.copy', $again))->toHaveCount(1)
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        ->and($lab->target->tables(FakeForge::DATABASE)['orders']['rows'])->toBe(48212)
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($forge->integrationEnabled($lab->targetSiteId(), 'laravel-scheduler'))->toBeTrue()
        ->and($forge->integrationEnabled($lab->targetSiteId(), 'horizon'))->toBeTrue()
        ->and($lab->targetSite()['quick_deploy'])->toBeTrue()
        ->and($forge->jobsOf($lab->targetSiteId()))->toHaveCount(2)
        ->and($forge->processesOf($lab->targetSiteId()))->toHaveCount(2)
        // The recreated cron entry was removed from the old site again, not the long-gone original.
        ->and($forge->jobsOf(FakeForge::SOURCE_SITE)->pluck('name')->all())->toBe(['Laravel Scheduler'])
        ->and($lab->timeline->first($lab->goLiveRequest()))->toBeGreaterThan($lab->when($lab->probed(FakeForge::SOURCE_IP, 503), 'the old site confirmed down again', $again));
})->with('late writes');

/** Ways the old site ends up serving again while a failed cutover is waiting to be retried. */
dataset('the old site comes back up', [
    'someone takes it out of maintenance mode in Forge' => [
        fn (MigrationLab $lab) => $lab->forge->switchIntegration(FakeForge::SOURCE_SITE, 'laravel-maintenance', false),
        'no longer in maintenance mode',
    ],
    'someone runs artisan up on the server, which Forge does not notice' => [
        fn (MigrationLab $lab) => $lab->sourceApp()->setDown(false),
        'answered a normal request with 200 instead of 503',
    ],
    'the old server stops answering at all' => [
        fn (MigrationLab $lab) => $lab->probe->answer(FakeForge::SOURCE_IP, null),
        'answered a normal request with no response instead of 503',
    ],
]);

test('the final import refuses to run again once the old site is no longer confirmed down', function (Closure $comeBack, string $reason) {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $final = $lab->timeline->mark();

    // The copy breaks off part of the way through.
    $lab->servers->before('pipeline.copy', function () use ($lab, $final) {
        if ($lab->servers->pipelines('pipeline.copy', $final) === []) {
            $lab->target->databases[FakeForge::DATABASE]['tables'] = array_slice($lab->source->tables(FakeForge::DATABASE), 0, 3, true);
        }
    });
    $lab->servers->failNext('pipeline.copy', 'ERROR 2013 (HY000) at line 8812: Lost connection to MySQL server during query', 1);

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    expect($lab->step($run, ImportFinalDatabase::class)->status)->toBe(StepStatus::Failed)
        ->and($lab->step($run, ImportFinalDatabase::class)->error)->toContain('Lost connection')
        ->and($lab->migration->status)->toBe(MigrationStatus::Finalizing)
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->target->tables(FakeForge::DATABASE))->toHaveCount(3);

    // While nobody is looking, the old site starts serving (and so writing) again.
    $comeBack($lab);
    $lab->source->databases[FakeForge::DATABASE]['tables']['orders'] = ['rows' => 48215, 'checksum' => '3000000003'];

    $targetData = $lab->target->databases;
    $resumed = $lab->timeline->mark();

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Failed);

    $step = $lab->step($run, ImportFinalDatabase::class);

    expect($step->status)->toBe(StepStatus::Failed)
        ->and($step->error)->toContain($reason)
        ->and($step->error)->toContain('Nothing further will be done until the old site is confirmed down')
        // The new database was not emptied, not written to, not copied over.
        ->and($lab->servers->pipelines('pipeline.copy', $resumed))->toBe([])
        ->and($lab->target->scripts('pipeline', $resumed))->toBe([])
        ->and($lab->target->sql($resumed))->each->toStartWith('SELECT ')
        ->and($lab->target->databases)->toBe($targetData)
        // Nothing after the import ran either.
        ->and($run->steps()->where('position', '>', $step->position)->get()->map(fn ($later) => $later->status->value)->unique()->values()->all())->toBe(['pending'])
        ->and($forge->writes(null, $resumed)->all())->toBe([])
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($lab->migration->status)->toBe(MigrationStatus::Finalizing)
        ->and($lab->credentialFilesLeftOn($lab->source))->toBe([])
        ->and($lab->credentialFilesLeftOn($lab->target))->toBe([]);

    // Retrying changes nothing for as long as the old site is not down.
    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Failed);

    expect($lab->servers->pipelines('pipeline.copy', $resumed))->toBe([])
        ->and($lab->target->databases)->toBe($targetData);
})->with('the old site comes back up');

test('a cutover whose copy broke off carries on once retried, with the old site still down', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $final = $lab->timeline->mark();

    $lab->servers->before('pipeline.copy', function () use ($lab, $final) {
        if ($lab->servers->pipelines('pipeline.copy', $final) === []) {
            $lab->target->databases[FakeForge::DATABASE]['tables'] = array_slice($lab->source->tables(FakeForge::DATABASE), 0, 3, true);
        }
    });
    $lab->servers->failNext('pipeline.copy', 'ERROR 2013 (HY000) at line 8812: Lost connection to MySQL server during query', 1);

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    $failed = $lab->step($run, ImportFinalDatabase::class);
    $record = fn () => $run->steps()->where('position', '<', $failed->position)->get()
        ->map(fn ($step) => [$step->step, $step->status->value, $step->started_at?->toIso8601String(), $step->finished_at?->toIso8601String(), $step->log])->all();
    $before = $record();

    expect($failed->status)->toBe(StepStatus::Failed)
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([]);

    $this->travel(10)->minutes();
    $resumed = $lab->timeline->mark();

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        // The steps of the window that had finished were not repeated…
        ->and($record())->toBe($before)
        ->and($forge->writeLines($lab->sourceServerPath().'*', $resumed))->toBe([])
        ->and($lab->source->scripts('app.artisan', $resumed))->toBe([])
        // …the copy was, from the start, and both sides match.
        ->and($lab->servers->pipelines('pipeline.copy', $resumed))->toHaveCount(1)
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->timeline->first($lab->goLiveRequest()))->toBeGreaterThan($lab->when($lab->pipeline('pipeline.copy'), 'the repeated copy', $resumed))
        ->and($forge->integrationEnabled($lab->targetSiteId(), 'laravel-scheduler'))->toBeTrue()
        ->and($forge->jobsOf($lab->targetSiteId()))->toHaveCount(2)
        ->and($forge->processesOf($lab->targetSiteId()))->toHaveCount(2);
});

test('a Redis that both sites share is not purged at cutover', function () {
    // The .env names a Redis on neither server. It is copied as it is, so the new site uses that same Redis.
    $lab = $this->lab = MigrationLab::rehearsed(['redis_host' => '10.0.0.30']);

    expect($lab->targetSite()['env'])->toContain("REDIS_HOST=10.0.0.30\n")
        ->and($lab->sharedRedis->databases[0])->toContain('acme_shop_database_queues:default:delayed');

    // In it: a job due tomorrow, and the cache store with everybody's session.
    $production = $lab->sharedRedis->databases;
    $final = $lab->timeline->mark();

    $run = $lab->succeed(RunType::Final);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        // Removing "the new site's" keys would have removed the live application's: the delayed job
        // would never run and every visitor would be signed out.
        ->and($lab->sharedRedis->databases)->toBe($production)
        ->and($lab->target->scripts('redis.purge', $final))->toBe([])
        ->and($lab->source->scripts('redis.purge', $final))->toBe([])
        ->and($lab->step($run, PurgeTargetRedis::class)->log)->toContain('10.0.0.30')
        // The delayed job is not "left behind": the new site's workers will find it in the same Redis.
        ->and($lab->migration->stateGet('window.left_behind'))->toBe(['ready' => 0, 'delayed' => 0])
        ->and($lab->step($run, DrainSourceQueues::class)->log)->toContain('The new site uses the same Redis')
        // Other sites' keys in the new server's own Redis were not touched either.
        ->and($lab->target->redis)->toBe([0 => ['other_database_queues:default'], 1 => ['other_database_other_cache_:menu']]);
});

test('the rehearsal leftovers of the new site are removed from its own Redis at cutover, and nobody else\'s keys', function () {
    $lab = $this->lab = MigrationLab::rehearsed();

    // Browsing the rehearsal site filled its cache from the trial data and queued a job.
    $lab->target->redis[0][] = 'acme_shop_database_queues:default';
    $lab->target->redis[1][] = 'acme_shop_database_acme_shop_cache_:settings';
    $lab->target->redis[1][] = 'acme_shop_database_acme_shop_cache_:products:page:1';
    $oldRedis = $lab->source->redis;
    $final = $lab->timeline->mark();

    $run = $lab->succeed(RunType::Final);

    $purged = $lab->when($lab->ssh($lab->target, 'redis.purge'), 'the purge of the new site\'s keys', $final);

    expect($lab->target->redis)->toBe([0 => ['other_database_queues:default'], 1 => ['other_database_other_cache_:menu']])
        ->and($lab->step($run, PurgeTargetRedis::class)->log)->toContain('Removed 3 key(s)')
        // Before the new site opened or anything on it could queue real work.
        ->and($purged)->toBeLessThan($lab->when($lab->forge('DELETE', $lab->targetSitePath().'/integrations/laravel-maintenance'), 'the new site opened', $final))
        ->and($purged)->toBeLessThan($lab->timeline->first($lab->goLiveRequest()))
        // The old server's Redis is the old site's: untouched.
        ->and($lab->source->redis)->toBe($oldRedis)
        ->and($lab->source->scripts('redis', $final))->toBe([]);
});

test('a Redis purge that fails does not strand the cutover: it can be tried again or left undone', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $lab->target->redis[1][] = 'acme_shop_database_acme_shop_cache_:settings';
    $lab->servers->failNextScript('unlink > /dev/null', '(error) NOAUTH Authentication required.');

    $run = $lab->start(RunType::Final);
    $lab->assertRun($run, RunStatus::Waiting);

    $step = $lab->step($run, PurgeTargetRedis::class);

    expect($step->status)->toBe(StepStatus::Waiting)
        ->and($step->error)->toStartWith('[ack] ')
        ->and($step->error)->toContain('NOAUTH', 'could not be cleared')
        // Still inside the window, before go-live: Abort is still on offer.
        ->and($lab->migration->stateGet('golive.started'))->toBeNull()
        ->and($lab->migration->status)->toBe(MigrationStatus::Finalizing);

    // Continue without clearing it.
    $run = $lab->resume($run, acknowledge: true);
    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->migration->stateGet('warnings.redis'))->toBeTrue()
        ->and($lab->step($run, PurgeTargetRedis::class)->log)->toContain('was not cleared, by choice')
        ->and($lab->target->redis[1])->toContain('acme_shop_database_acme_shop_cache_:settings');
});

test('checking again after a failed Redis purge clears it and goes on', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $lab->target->redis[1][] = 'acme_shop_database_acme_shop_cache_:settings';
    $lab->servers->failNextScript('unlink > /dev/null', 'Could not connect to Redis at 127.0.0.1:6379: Connection refused');

    $run = $lab->start(RunType::Final);
    $lab->assertRun($run, RunStatus::Waiting);

    $run = $lab->resume($run);
    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->migration->stateGet('warnings.redis'))->toBeNull()
        ->and($lab->target->redis[1])->not->toContain('acme_shop_database_acme_shop_cache_:settings');
});

test('a database URL added to the old site after the rehearsal stops the cutover while the old site is still up', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;
    $final = $lab->timeline->mark();

    $forge->sites[FakeForge::SOURCE_SITE]['env'] .= "\nDB_URL=mysql://forge:secret@".FakeForge::SOURCE_IP."/acme_shop\n";

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Failed);

    $step = $lab->step($run, WriteEnvironment::class);

    expect($step->status)->toBe(StepStatus::Failed)
        ->and($step->error)->toContain('DB_URL')
        // It stopped before the downtime window: the old site is up and nothing on it was changed.
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($forge->writeLines($lab->sourceServerPath().'*', $final))->toBe([])
        ->and($forge->requests('PUT', $lab->targetSitePath().'/environment', $final)->all())->toBe([])
        ->and($lab->targetSite()['env'])->not->toContain('DB_URL');
});

// ----- DNS before the window ----------------------------------------------------

test('a long DNS TTL holds the cutover before anything is touched, until the person says to go on', function () {
    $lab = $this->lab = MigrationLab::rehearsed();

    $lab->probe->pointDnsAt(FakeForge::DOMAIN, [FakeForge::SOURCE_IP], ttl: 3600);

    $started = $lab->timeline->mark();
    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, CheckCutoverReadiness::class)->error)->toStartWith('[ack] The DNS TTL for '.FakeForge::DOMAIN.' is 3600s.')
        ->and($lab->forge->writeLines(null, $started))->toBe([])
        ->and($lab->sourceApp()->down)->toBeFalse();

    $lab->assertRun($lab->resume($run, acknowledge: true), RunStatus::Succeeded);
});

test('behind Cloudflare or another proxy the TTL of the public record does not hold the cutover', function (array $addresses, string $says) {
    $lab = $this->lab = MigrationLab::rehearsed();

    // What public DNS shows for a proxied name says nothing about how long the switch takes.
    $lab->probe->pointDnsAt(FakeForge::DOMAIN, $addresses, ttl: 3600);
    $lab->probe->origins[FakeForge::DOMAIN] = FakeForge::SOURCE_IP;

    $run = $lab->succeed(RunType::Final);

    expect($lab->step($run, CheckCutoverReadiness::class)->log)->toContain($says)
        ->and($lab->step($run, CheckCutoverReadiness::class)->log)->toContain('without waiting for DNS')
        ->and($lab->migration->status)->toBe(MigrationStatus::CutOver);
})->with([
    'Cloudflare' => [['188.114.97.5', '188.114.96.5'], 'The name is behind Cloudflare'],
    'another proxy' => [['198.51.100.7'], 'Something sits in front of the name'],
]);

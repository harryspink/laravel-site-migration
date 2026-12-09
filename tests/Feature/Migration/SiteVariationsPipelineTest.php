<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\StartTargetProcesses;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    // Skipped tests never made a lab.
    ($this->lab ?? null)?->cleanUp();
});

/** Cron entries without what changes when one is deleted and recreated. */
function entriesWithoutIds(array $entries): array
{
    return collect($entries)->map(fn (array $entry) => Arr::except($entry, ['id', 'created_at', 'updated_at']))->sortBy('command')->values()->all();
}

/**
 * Both servers hold more of everything than fits on one page of a Forge
 * list (30), and what the migration has to find is never on the first
 * page: the old site's processes and cron entries, the database, database
 * user and site it created itself, and the old site's redirect rules.
 */
test('on servers crowded with other sites, everything is still found, made once and put back', function () {
    $lab = $this->lab = MigrationLab::boot(['crowded' => true]);
    $forge = $lab->forge;

    $sourceBefore = $lab->sourceState();
    $crowd = fn () => [$forge->crowdOn(FakeForge::SOURCE_SERVER), $forge->crowdOn(FakeForge::TARGET_SERVER)];
    $crowdBefore = $crowd();
    $bystandersBefore = $lab->bystanders();

    expect($crowdBefore[1]['sites'])->toHaveCount(FakeForge::CROWD)
        ->and($crowdBefore[0]['background processes'])->toHaveCount(FakeForge::CROWD);

    // ---- two rehearsals: the second finds what the first made ---------------
    $lab->succeed(RunType::Rehearsal);

    $created = [
        'site' => $lab->targetSiteId(),
        'database' => $lab->migration->stateGet('target.database_id'),
        'database user' => $lab->migration->stateGet('target.database_user_id'),
    ];
    $second = $lab->timeline->mark();

    $lab->succeed(RunType::Rehearsal);

    $creations = collect($forge->writes(null, $second))
        ->filter(fn (array $request) => $request['method'] === 'POST')
        ->map(fn (array $request) => $request['path'])
        ->reject(fn (string $path) => Str::endsWith($path, ['/deployments', '/integrations/laravel-maintenance']))
        ->values()->all();

    $rules = fn (array $site) => collect($site['redirect_rules'])->map(fn (array $rule) => Arr::only($rule, ['from', 'to', 'type']))->sortBy('from')->values()->all();

    expect($creations)->toBe([])
        ->and($forge->sitesOn(FakeForge::TARGET_SERVER)->where('name', FakeForge::DOMAIN)->pluck('id')->all())->toBe([$created['site']])
        ->and($forge->databasesOn(FakeForge::TARGET_SERVER)->where('name', FakeForge::DATABASE)->pluck('id')->all())->toBe([$created['database']])
        ->and($forge->databaseUsersOn(FakeForge::TARGET_SERVER)->where('name', FakeForge::DATABASE)->pluck('id')->all())->toBe([$created['database user']])
        // All of the old site's redirect rules, the ones past the first page included, exactly once.
        ->and($lab->sourceSite()['redirect_rules'])->toHaveCount(FakeForge::CROWD + 1)
        ->and($rules($lab->targetSite()))->toBe($rules($lab->sourceSite()))
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->sourceState())->toBe($sourceBefore)
        ->and($crowd())->toBe($crowdBefore);

    // ---- cutover ------------------------------------------------------------
    $final = $lab->timeline->mark();

    $lab->succeed(RunType::Final);

    $site = $lab->targetSiteId();

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        // The old site's own processes and cron entries were found among everyone else's…
        ->and($forge->processes[FakeForge::WORKER_PROCESS]['status'])->toBe('stopped')
        ->and($forge->processes[FakeForge::HORIZON_PROCESS]['status'])->toBe('stopped')
        ->and($forge->jobs)->not->toHaveKey(FakeForge::CRON_JOB)
        ->and($lab->migration->stateGet('window.stopped_processes'))->toEqualCanonicalizing([FakeForge::WORKER_PROCESS, FakeForge::HORIZON_PROCESS])
        // …and the new site got its own, not a neighbour's that runs the same command.
        ->and($forge->processesOf($site)->pluck('command')->sort()->values()->all())->toBe([
            'php8.4 artisan horizon',
            'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
        ])
        ->and($forge->jobsOf($site)->pluck('command')->sort()->values()->all())->toBe([
            'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan reports:send --daily',
            'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan schedule:run',
        ])
        ->and($crowd())->toBe($crowdBefore)
        ->and($lab->bystanders())->toBe($bystandersBefore);

    // Not one request that changes anything was addressed to somebody else's site, process or cron entry.
    $foreign = collect($forge->writes(null, 0))->map(fn (array $request) => $request['method'].' '.$request['path'])
        ->filter(fn (string $line) => (bool) preg_match('#/(sites|background-processes|scheduled-jobs|schemas|users)/[1-9]\d{5,}(/|$)#', $line))
        ->values()->all();

    expect($foreign)->toBe([]);

    // ---- rollback -----------------------------------------------------------
    $lab->succeed(RunType::Rollback);

    $after = $lab->sourceState();

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        ->and($forge->processesOf($site)->all())->toBe([])
        ->and($forge->jobsOf($site)->all())->toBe([])
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and(collect($after['forge processes'])->sortBy('id')->values()->all())->toBe(collect($sourceBefore['forge processes'])->sortBy('id')->values()->all())
        ->and(entriesWithoutIds($after['forge cron entries']))->toBe(entriesWithoutIds($sourceBefore['forge cron entries']))
        ->and($crowd())->toBe($crowdBefore)
        ->and($lab->bystanders())->toBe($bystandersBefore);
});

test('a zero-downtime site is cut over and rolled back in its release directory', function () {
    $lab = $this->lab = MigrationLab::rehearsed(['zero_downtime' => true]);
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();
    $current = '/home/forge/'.FakeForge::DOMAIN.'/current';

    expect($lab->targetApp()->appPath())->toBe($current);

    $final = $lab->timeline->mark();

    $lab->succeed(RunType::Final);

    $site = $lab->targetSiteId();

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        // Processes and cron entries run from the current release, as on the old server.
        ->and($forge->processesOf($site)->pluck('directory')->unique()->values()->all())->toBe([$current])
        ->and($forge->jobsOf($site)->pluck('command')->sort()->values()->all())->toBe([
            "php8.4 {$current}/artisan reports:send --daily",
            "php8.4 {$current}/artisan schedule:run",
        ])
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        // Every artisan command of the cutover ran in a release directory, never in the bare site root.
        ->and(collect([...$lab->source->scripts('app.artisan', $final), ...$lab->target->scripts('app.artisan', $final)])
            ->pluck('script')->reject(fn (string $script) => str_contains($script, $current))->values()->all())->toBe([]);

    $lab->succeed(RunType::Rollback);

    $after = $lab->sourceState();

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and(entriesWithoutIds($after['forge cron entries']))->toBe(entriesWithoutIds($sourceBefore['forge cron entries']))
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT);
});

test('an isolated site goes live with its processes running as the site\'s own user, if Forge\'s API takes that user', function () {
    $lab = $this->lab = MigrationLab::rehearsed(['isolated' => true]);
    $forge = $lab->forge;
    $forge->processesMayRunAsSiteUser = true;

    $lab->succeed(RunType::Final);

    $site = $lab->targetSiteId();

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($forge->processesOf($site)->pluck('user')->unique()->values()->all())->toBe(['acme'])
        ->and($forge->jobsOf($site)->pluck('user')->unique()->values()->all())->toBe(['acme'])
        ->and($forge->processesOf($site)->pluck('directory')->unique()->values()->all())->toBe(['/home/acme/'.FakeForge::DOMAIN]);
});

/*
 * Forge's API description allows only "root" and "forge" as the user of a background
 * process. If that is how the real Forge behaves, an isolated site's worker cannot be
 * created through the API. That is found out with the old site already down, so the
 * step must not simply fail: it starts what it can, then asks.
 */
test('go-live pauses when Forge refuses a process for an isolated site, and carries on once it is made by hand', function () {
    $lab = $this->lab = MigrationLab::rehearsed(['isolated' => true]);
    $forge = $lab->forge;
    $worker = 'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90';

    $run = $lab->start(RunType::Final);

    $lab->assertRun($run, RunStatus::Waiting);

    $site = $lab->targetSiteId();
    $step = $lab->step($run, StartTargetProcesses::class);

    expect($step->status)->toBe(StepStatus::Waiting)
        ->and($step->error)->toStartWith('[ack] ')
        ->and($step->error)->toContain($worker, 'user acme', '/home/acme/'.FakeForge::DOMAIN, '2 process(es)', 'by hand')
        // Horizon is Forge's own to start, and was: only the refused worker waits for a person.
        ->and($forge->integrationEnabled($site, 'horizon'))->toBeTrue()
        ->and($forge->processesOf($site)->pluck('command')->all())->not->toContain($worker)
        // The old site is down and stays down; nothing later has run.
        ->and($lab->migration->stateGet('golive.started'))->toBeTrue()
        ->and($forge->integrationEnabled($site, 'laravel-scheduler'))->toBeFalse()
        ->and($run->steps()->where('position', '>', $step->position)->get()->map(fn ($later) => $later->status->value)->unique()->values()->all())->toBe(['pending']);

    // Checking again without having made it asks again.
    $run = $lab->resume($run);
    $lab->assertRun($run, RunStatus::Waiting);

    // The person creates it in Forge, as the site's user, and checks again.
    $forge->createProcessByHand($site, ['command' => $worker, 'user' => 'acme', 'directory' => '/home/acme/'.FakeForge::DOMAIN, 'processes' => 2]);

    $run = $lab->resume($run);
    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($forge->processesOf($site)->where('command', $worker))->toHaveCount(1)
        ->and($forge->integrationEnabled($site, 'laravel-scheduler'))->toBeTrue()
        ->and($lab->migration->stateGet('warnings.processes'))->toBeNull();

    // Rolling back stops the hand-made process too: it works from what Forge has, not from a list.
    $lab->succeed(RunType::Rollback);

    expect($lab->targetActivity())->toBe(MigrationLab::DORMANT);
});

test('go-live can continue without a process Forge refuses, and says so afterwards', function () {
    $lab = $this->lab = MigrationLab::rehearsed(['isolated' => true]);
    $worker = 'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90';

    $run = $lab->start(RunType::Final);
    $lab->assertRun($run, RunStatus::Waiting);

    $run = $lab->resume($run, acknowledge: true);
    $lab->assertRun($run, RunStatus::Succeeded);

    $step = $lab->step($run, StartTargetProcesses::class);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->migration->stateGet('warnings.processes'))->toBe([$worker])
        ->and($step->log)->toContain('Not started, left for you to create in Forge', $worker)
        ->and($lab->forge->processesOf($lab->targetSiteId())->pluck('command')->all())->not->toContain($worker)
        ->and($lab->forge->integrationEnabled($lab->targetSiteId(), 'laravel-scheduler'))->toBeTrue();
});

test('a rehearsal ends dormant even when Forge starts the scheduler by itself on a new Laravel site', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;
    $forge->newSitesStartScheduler = true;

    $lab->succeed(RunType::Rehearsal);

    $site = $lab->targetSiteId();

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($forge->requests('DELETE', $lab->targetSitePath().'/integrations/laravel-scheduler'))->toHaveCount(1);

    // And the cutover still switches it on, once.
    $lab->succeed(RunType::Final);

    expect($forge->integrationEnabled($site, 'laravel-scheduler'))->toBeTrue()
        ->and($forge->jobsOf($site)->where('command', 'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan schedule:run'))->toHaveCount(1);
});

test('a scheduler Forge started by itself is stopped before the new site holds the production .env and a copy of the data', function () {
    $lab = $this->lab = MigrationLab::boot();
    $lab->forge->newSitesStartScheduler = true;

    $lab->succeed(RunType::Rehearsal);

    $target = $lab->targetSitePath();
    $schedulerOff = $lab->when($lab->forge('DELETE', $target.'/integrations/laravel-scheduler'), 'the scheduler switched off');

    expect($schedulerOff)->toBeLessThan($lab->when($lab->forge('PUT', $target.'/environment'), 'the .env written'))
        ->and($schedulerOff)->toBeLessThan($lab->when($lab->pipeline('pipeline.copy'), 'the trial copy'))
        ->and($schedulerOff)->toBeLessThan($lab->when($lab->forge('POST', $target.'/deployments'), 'the first deployment'));
});

/**
 * Not every site runs its scheduler through Forge's scheduler integration:
 * a cron entry on the site that calls `artisan schedule:run` does the same.
 */
test('a scheduler that runs from a hand-made cron entry still runs on the new site after cutover, once', function () {
    $lab = $this->lab = MigrationLab::boot(['scheduler_by_hand' => true]);
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();

    $schedulers = fn (int $site) => $forge->jobsOf($site)->filter(fn (array $job) => str_contains($job['command'], 'artisan schedule:run'))->values();

    expect($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-scheduler'))->toBeFalse()
        ->and($schedulers(FakeForge::SOURCE_SITE))->toHaveCount(1);

    $lab->succeed(RunType::Rehearsal);

    $site = $lab->targetSiteId();

    expect($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->sourceState())->toBe($sourceBefore);

    $lab->succeed(RunType::Final);

    // The new site runs its schedule: one entry, every minute, as on the old server.
    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($schedulers($site))->toHaveCount(1)
        ->and($schedulers($site)[0]['cron'])->toBe('* * * * *')
        ->and($schedulers($site)[0]['user'])->toBe('forge')
        ->and($forge->jobsOf($site)->pluck('command')->sort()->values()->all())->toBe([
            'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan reports:send --daily',
            'php8.4 /home/forge/'.FakeForge::DOMAIN.'/artisan schedule:run',
        ]);

    $lab->succeed(RunType::Rollback);

    $after = $lab->sourceState();

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        ->and($forge->jobsOf($site)->all())->toBe([])
        ->and($schedulers(FakeForge::SOURCE_SITE))->toHaveCount(1)
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and(entriesWithoutIds($after['forge cron entries']))->toBe(entriesWithoutIds($sourceBefore['forge cron entries']));
});

<?php

use App\Enums\MigrationStatus;
use App\Enums\RunType;
use Illuminate\Support\Arr;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

/**
 * The old site here uses everything Forge offers a Laravel site: Octane,
 * Reverb and Inertia SSR (which serve requests), Pulse on top of Horizon
 * and the scheduler (which do work), Composer and npm credentials, a
 * heartbeat and a password-protected path.
 */
test('a site with every integration is rehearsed serving-only, goes live completely, and rolls back completely', function () {
    $lab = $this->lab = MigrationLab::boot(['full' => true]);
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();

    // ---- rehearsal ---------------------------------------------------------
    $lab->succeed(RunType::Rehearsal);

    $site = $lab->targetSiteId();
    $target = $lab->targetSitePath();
    $integrations = fn () => collect($lab->targetSite()['integrations'])->except('laravel-maintenance')->filter(fn (array $integration) => $integration['enabled'])->keys()->all();
    $commands = fn () => $forge->processesOf($site)->pluck('command')->sort()->values()->all();

    $serving = [
        'php8.4 artisan inertia:start-ssr',
        'php8.4 artisan octane:start --server=swoole --port=8000',
        'php8.4 artisan reverb:start --host=ws.'.FakeForge::DOMAIN.' --port=8080',
    ];

    // What serves requests runs, configured as on the old site…
    expect($forge->requests('POST', $target.'/integrations/octane')->pluck('body')->all())->toBe([['port' => '8000', 'server' => 'swoole']])
        ->and($forge->requests('POST', $target.'/integrations/reverb')->pluck('body')->all())->toBe([['host' => 'ws.'.FakeForge::DOMAIN, 'port' => '8080', 'connections' => 2000]])
        ->and($forge->requests('POST', $target.'/integrations/inertia'))->toHaveCount(1)
        ->and($integrations())->toEqualCanonicalizing(['octane', 'reverb', 'inertia'])
        ->and($commands())->toBe($serving)
        // …and nothing that does work of its own.
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($forge->jobsOf($site)->all())->toBe([])
        ->and($lab->targetSite()['quick_deploy'])->toBeFalse()
        ->and($lab->targetSite()['heartbeats'])->toBe([])
        ->and($lab->targetSite()['webhooks'])->toBe([]);

    // Private package credentials came along, before the first deployment needed them.
    expect($lab->targetSite()['composer_credentials'])->toBe($lab->sourceSite()['composer_credentials'])
        ->and($lab->targetSite()['npm_credentials'])->toBe($lab->sourceSite()['npm_credentials'])
        ->and($lab->when($lab->forge('POST', $target.'/composer/credentials'), 'the Composer credentials copied'))
        ->toBeLessThan($lab->when($lab->forge('POST', $target.'/deployments'), 'the first deployment'))
        ->and($lab->when($lab->forge('POST', $target.'/npm/credentials'), 'the npm credentials copied'))
        ->toBeLessThan($lab->when($lab->forge('POST', $target.'/deployments'), 'the first deployment'));

    // Their secrets are not in anything a person reads afterwards.
    foreach ($lab->migration->runs()->with('steps')->get()->pluck('steps')->flatten() as $step) {
        expect((string) $step->log.$step->error)->not->toContain(FakeForge::COMPOSER_PASSWORD)
            ->and((string) $step->log.$step->error)->not->toContain(FakeForge::NPM_TOKEN)
            ->and((string) $step->log.$step->error)->not->toContain(FakeForge::STRIPE_SECRET)
            ->and((string) $step->log.$step->error)->not->toContain($lab->migration->stateGet('target.db.password'));
    }

    expect(array_keys(MigrationLab::changedEnvLines($lab->sourceSite()['env'], $lab->targetSite()['env'])))->each->toBeIn(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'])
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([])
        ->and($lab->sourceState())->toBe($sourceBefore);

    // ---- cutover -----------------------------------------------------------
    $final = $lab->timeline->mark();

    $lab->succeed(RunType::Final);

    $confirmedDown = $lab->when($lab->probed(FakeForge::SOURCE_IP, 503), 'the old site confirmed down', $final);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        ->and($lab->timeline->first($lab->goLiveRequest()))->toBeGreaterThan($confirmedDown)
        ->and($integrations())->toEqualCanonicalizing(['laravel-scheduler', 'horizon', 'pulse', 'octane', 'reverb', 'inertia'])
        ->and($commands())->toBe(collect([
            ...$serving,
            'php8.4 artisan horizon',
            'php8.4 artisan pulse:check',
            'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
        ])->sort()->values()->all())
        ->and($forge->jobsOf($site))->toHaveCount(2)
        ->and($lab->targetSite()['quick_deploy'])->toBeTrue()
        ->and(array_column($lab->targetSite()['webhooks'], 'url'))->toBe(['https://hooks.example.com/deployed'])
        // The heartbeat is recreated with the same schedule (its ping URL is necessarily a new one).
        ->and($forge->requests('POST', $target.'/heartbeats')->pluck('body')->all())->toBe([['name' => 'Nightly reports', 'grace_period' => 5, 'frequency' => 1440]])
        // Octane keeps the application in memory: it was told to start over after the final import.
        ->and(collect($lab->target->scripts('app.artisan', $final))->pluck('script')->filter(fn (string $script) => str_contains($script, 'octane:reload'))->count())->toBe(1)
        ->and($lab->when($lab->ssh($lab->target, 'app.artisan', 'octane:reload'), 'Octane reloaded', $final))->toBeGreaterThan($lab->when($lab->pipeline('pipeline.copy'), 'the final copy', $final));

    // On the old server: what works is stopped (Pulse included), what only serves is left for a rollback.
    $status = fn (int $process) => $forge->processes[$process]['status'];

    expect([$status(FakeForge::WORKER_PROCESS), $status(FakeForge::HORIZON_PROCESS), $status(FakeForge::PULSE_PROCESS)])->toBe(['stopped', 'stopped', 'stopped'])
        ->and([$status(FakeForge::OCTANE_PROCESS), $status(FakeForge::REVERB_PROCESS), $status(FakeForge::INERTIA_PROCESS)])->toBe(['running', 'running', 'running'])
        ->and($lab->sourceApp()->down)->toBeTrue();

    // ---- rollback ----------------------------------------------------------
    $rollback = $lab->timeline->mark();

    $lab->succeed(RunType::Rollback);

    $after = $lab->sourceState();
    $withoutIds = fn (array $entries) => collect($entries)->map(fn (array $entry) => Arr::except($entry, ['id', 'created_at', 'updated_at']))->sortBy('command')->values()->all();

    expect($lab->migration->status)->toBe(MigrationStatus::RolledBack)
        // The new site is back to serving-only (and closed)…
        ->and($integrations())->toEqualCanonicalizing(['octane', 'reverb', 'inertia'])
        ->and($commands())->toBe($serving)
        ->and($forge->jobsOf($site)->all())->toBe([])
        ->and($lab->targetSite()['quick_deploy'])->toBeFalse()
        ->and($lab->targetSite()['heartbeats'])->toBe([])
        ->and($lab->targetSite()['webhooks'])->toBe([])
        ->and($lab->targetApp()->down)->toBeTrue()
        ->and($lab->target->scripts('mysql.dump-to-file', $rollback))->toHaveCount(1)
        // …and the old one is whole again.
        ->and($lab->sourceApp()->down)->toBeFalse()
        ->and($after['forge site'])->toBe($sourceBefore['forge site'])
        ->and($after['forge processes'])->toBe($sourceBefore['forge processes'])
        ->and($withoutIds($after['forge cron entries']))->toBe($withoutIds($sourceBefore['forge cron entries']));
});

test('completing with "disarm" also turns Pulse off on the old site, and nothing that only serves', function () {
    $lab = $this->lab = MigrationLab::cutOver(['full' => true]);
    $forge = $lab->forge;
    $source = $forge->sourceSitePath();
    $completing = $lab->timeline->mark();

    $lab->succeed(RunType::Complete, ['disarm' => true]);

    expect($lab->migration->status)->toBe(MigrationStatus::Completed)
        ->and($forge->writeLines($lab->sourceServerPath().'*', $completing))->toEqualCanonicalizing([
            'DELETE '.$source.'/integrations/laravel-scheduler',
            'DELETE '.$source.'/integrations/horizon',
            'DELETE '.$source.'/integrations/pulse',
        ])
        ->and(collect($lab->sourceSite()['integrations'])->filter(fn (array $integration) => $integration['enabled'])->keys()->all())
        ->toEqualCanonicalizing(['octane', 'reverb', 'inertia', 'laravel-maintenance'])
        ->and($lab->sourceApp()->down)->toBeTrue();
});

<?php

use App\Enums\MigrationStatus;
use App\Forge\ForgeException;
use App\Jobs\PrepareMigration;
use App\Migration\Preflight;
use App\Migration\SnapshotBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Support\Fixtures;

function draft(array $attributes = [])
{
    return Fixtures::migration(['snapshot' => null, 'preflight' => null, 'options' => ['target_ip' => Fixtures::TARGET_IP], ...$attributes]);
}

function fakeSnapshot(?Throwable $failure = null): void
{
    test()->mock(SnapshotBuilder::class, function (MockInterface $mock) use ($failure) {
        $expectation = $mock->shouldReceive('build')->with(1, 11);

        $failure ? $expectation->andThrow($failure) : $expectation->andReturn(Fixtures::snapshot());
    });
}

it('marks the migration as being read and queues the job', function () {
    Queue::fake();
    $migration = draft();

    PrepareMigration::request($migration, servers: true);

    expect($migration->fresh()->preflight)->toMatchArray(['status' => 'reading', 'error' => null, 'servers' => ['status' => 'running']]);
    Queue::assertPushed(PrepareMigration::class, fn ($job) => $job->migrationId === $migration->id && $job->servers);
});

it('reads the site, picks a dedicated database user and stores the checks, without logging in to any server', function () {
    $migration = draft();
    fakeSnapshot();

    $this->mock(Preflight::class, function (MockInterface $mock) {
        $mock->shouldReceive('api')
            ->once()
            ->withArgs(fn ($snapshot, $target, $database) => $target === 2 && $database === ['name' => 'shop', 'user' => 'shop'])
            ->andReturn([['key' => 'target.php', 'level' => 'ok', 'title' => 'PHP 8.4 is installed on the new server', 'detail' => '']]);
        $mock->shouldNotReceive('servers');
    });

    PrepareMigration::dispatchSync($migration->id);

    $migration->refresh();

    expect($migration->preflight['status'])->toBe('ready')
        ->and($migration->preflight['api'])->toHaveCount(1)
        ->and($migration->preflight)->not->toHaveKey('servers')
        // The old site connects as the shared "forge" MySQL user, whose password differs on the new server.
        ->and($migration->option('database'))->toBe(['name' => 'shop', 'user' => 'shop'])
        ->and($migration->option('target_ip'))->toBe(Fixtures::TARGET_IP)
        ->and($migration->snap('site.name'))->toBe(Fixtures::DOMAIN);
});

it('stores the snapshot encrypted', function () {
    $migration = draft();
    fakeSnapshot();
    $this->mock(Preflight::class, fn (MockInterface $mock) => $mock->shouldReceive('api')->andReturn([]));

    PrepareMigration::dispatchSync($migration->id);

    $raw = DB::table('site_migrations')->where('id', $migration->id)->value('snapshot');

    expect($raw)->not->toBeEmpty()
        ->not->toContain(Fixtures::DB_PASSWORD)
        ->not->toContain('DB_PASSWORD')
        ->and($migration->fresh()->snap('env'))->toContain(Fixtures::DB_PASSWORD);
});

it('keeps a database name and user that were already chosen', function () {
    $migration = draft(['options' => ['database' => ['name' => 'shop_v2', 'user' => 'shop_v2_user']]]);
    fakeSnapshot();

    $this->mock(Preflight::class, function (MockInterface $mock) {
        $mock->shouldReceive('api')
            ->withArgs(fn ($snapshot, $target, $database) => $database === ['name' => 'shop_v2', 'user' => 'shop_v2_user'])
            ->once()
            ->andReturn([]);
    });

    PrepareMigration::dispatchSync($migration->id);

    expect($migration->fresh()->option('database'))->toBe(['name' => 'shop_v2', 'user' => 'shop_v2_user']);
});

it('adds the server checks and the list of files not in git when asked', function () {
    $migration = draft();
    fakeSnapshot();

    $this->mock(Preflight::class, function (MockInterface $mock) {
        $mock->shouldReceive('api')->andReturn([]);
        $mock->shouldReceive('servers')->once()->andReturn([
            'checks' => [['key' => 'database', 'level' => 'block', 'title' => 'The database cannot be dumped', 'detail' => 'Access denied using '.Fixtures::DB_PASSWORD]],
            'untracked_files' => ['storage/oauth-private.key'],
            'app' => ['laravel' => '13.0.0'],
        ]);
    });

    PrepareMigration::dispatchSync($migration->id, true);

    $servers = $migration->fresh()->preflight['servers'];

    expect($servers['status'])->toBe('done')
        ->and($servers['untracked_files'])->toBe(['storage/oauth-private.key'])
        ->and($servers['checks'][0]['detail'])->toBe('Access denied using ********');
});

it('reports a Forge failure instead of leaving the page waiting', function () {
    $migration = draft();
    fakeSnapshot(new ForgeException('Forge GET /orgs/acme/sites/11 failed (401): Unauthenticated.', 401));
    $this->mock(Preflight::class, fn (MockInterface $mock) => $mock->shouldNotReceive('api'));

    PrepareMigration::dispatchSync($migration->id, true);

    $preflight = $migration->fresh()->preflight;

    expect($preflight['status'])->toBe('failed')
        ->and($preflight['error'])->toContain('Unauthenticated')
        ->and($preflight['servers']['status'])->toBe('failed')
        ->and($migration->fresh()->snapshot)->toBeNull();
});

it('keeps the Forge checks when the server checks blow up', function () {
    $migration = draft();
    fakeSnapshot();

    $this->mock(Preflight::class, function (MockInterface $mock) {
        $mock->shouldReceive('api')->andReturn([['key' => 'a', 'level' => 'ok', 'title' => 'Fine', 'detail' => '']]);
        $mock->shouldReceive('servers')->andThrow(new RuntimeException('ssh: connect to host timed out'));
    });

    PrepareMigration::dispatchSync($migration->id, true);

    $preflight = $migration->fresh()->preflight;

    expect($preflight['status'])->toBe('ready')
        ->and($preflight['api'])->toHaveCount(1)
        ->and($preflight['servers'])->toBe(['status' => 'failed', 'error' => 'ssh: connect to host timed out']);
});

it('leaves a migration alone once it has started', function (MigrationStatus $status) {
    $migration = Fixtures::migration(['status' => $status]);
    $before = $migration->fresh()->only(['snapshot', 'preflight', 'options']);

    $this->mock(SnapshotBuilder::class, fn (MockInterface $mock) => $mock->shouldNotReceive('build'));

    PrepareMigration::dispatchSync($migration->id, true);

    expect($migration->fresh()->only(['snapshot', 'preflight', 'options']))->toEqual($before);
})->with([MigrationStatus::Rehearsing, MigrationStatus::Rehearsed, MigrationStatus::Finalizing, MigrationStatus::CutOver, MigrationStatus::Completed]);

it('clears the waiting state when the worker dies', function () {
    $migration = draft(['preflight' => ['status' => 'reading', 'servers' => ['status' => 'running']]]);

    (new PrepareMigration($migration->id, true))->failed(new RuntimeException('killed'));

    $preflight = $migration->fresh()->preflight;

    expect($preflight['status'])->toBe('failed')
        ->and($preflight['error'])->toContain('killed')
        ->and($preflight['servers']['status'])->toBe('failed');
});

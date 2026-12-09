<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Jobs\Heartbeat;
use App\Migration\SiteProbe;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Fixtures;

function probeAnswering(?int $status): void
{
    app()->instance(SiteProbe::class, new class($status) extends SiteProbe
    {
        public function __construct(private ?int $answer) {}

        public function status(string $ip, string $host, string $path = '/', bool $https = false): ?int
        {
            return $this->answer;
        }
    });
}

function maintenance(bool $enabled): void
{
    Http::fake([
        'forge.laravel.com/api/orgs/acme/servers/1/sites/11/integrations/laravel-maintenance' => Http::response([
            'data' => ['id' => '1', 'type' => 'integrations', 'attributes' => ['enabled' => $enabled]],
        ]),
    ]);
}

// ----- migrator:user ---------------------------------------------------------------

it('creates a login that can sign in straight away', function () {
    $this->artisan('migrator:user', ['email' => 'Sam@Example.com', '--name' => 'Sam'])
        ->expectsQuestion('Password', 'a-long-password')
        ->assertSuccessful();

    $user = User::where('email', 'sam@example.com')->first();

    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('Sam')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('a-long-password', $user->password))->toBeTrue();
});

it('resets the password of an existing login', function () {
    $user = User::factory()->create(['email' => 'sam@example.com', 'name' => 'Sam']);

    $this->artisan('migrator:user', ['email' => 'sam@example.com'])
        ->expectsQuestion('New password', 'another-long-password')
        ->assertSuccessful();

    expect(User::count())->toBe(1)
        ->and(Hash::check('another-long-password', $user->fresh()->password))->toBeTrue();
});

it('rejects an address that is not an email', function () {
    $this->artisan('migrator:user', ['email' => 'not-an-email', '--name' => 'Sam'])
        ->expectsQuestion('Password', 'a-long-password')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

// ----- migrator:watch --------------------------------------------------------------

it('raises an alert when the old copy of a cut-over site is back up', function () {
    Queue::fake();
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver]);
    maintenance(enabled: false);
    probeAnswering(200);

    $this->artisan('migrator:watch')->assertSuccessful();

    expect($migration->fresh()->source_alert)->toContain('no longer in maintenance mode')
        ->and($migration->fresh()->source_checked_at)->not->toBeNull();
});

it('raises an alert when Forge says maintenance but the old site answers normally', function () {
    Queue::fake();
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver]);
    maintenance(enabled: true);
    probeAnswering(200);

    $this->artisan('migrator:watch');

    expect($migration->fresh()->source_alert)->toContain('200 instead of 503');
});

it('clears the alert once the old site is down again', function () {
    Queue::fake();
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver, 'source_alert' => 'It was up.']);
    maintenance(enabled: true);
    probeAnswering(503);

    $this->artisan('migrator:watch');

    expect($migration->fresh()->source_alert)->toBeNull();
});

it('only watches sites that are cut over and not yet completed', function (MigrationStatus $status) {
    Queue::fake();
    $migration = Fixtures::migration(['status' => $status]);
    Http::fake();

    $this->artisan('migrator:watch')->assertSuccessful();

    Http::assertNothingSent();
    expect($migration->fresh()->source_checked_at)->toBeNull();
})->with([MigrationStatus::Draft, MigrationStatus::Rehearsed, MigrationStatus::Finalizing, MigrationStatus::RolledBack, MigrationStatus::Completed, MigrationStatus::Discarded]);

it('fails runs with no sign of life and records that the scheduler and worker are alive', function () {
    Queue::fake();
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsing]);
    $run = $migration->runs()->create(['type' => RunType::Rehearsal, 'status' => RunStatus::Running, 'heartbeat_at' => now()->subHour()]);

    $this->artisan('migrator:watch')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and(Cache::get('migrator:scheduler-seen'))->not->toBeNull();

    Queue::assertPushed(Heartbeat::class);

    (new Heartbeat)->handle();

    expect(Cache::get('migrator:worker-seen'))->not->toBeNull();
});

it('is scheduled every five minutes', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'migrator:watch'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/5 * * * *');
});

// ----- migrator:probe --------------------------------------------------------------

it('lists servers read-only', function () {
    Http::fake([
        'forge.laravel.com/api/orgs/acme/servers?*' => Http::response(Fixtures::jsonApiList('servers', [
            ['id' => 1, 'name' => 'old-server', 'ip_address' => Fixtures::SOURCE_IP, 'php_version' => 'php84', 'database_type' => 'mysql8'],
        ])),
    ]);

    $this->artisan('migrator:probe')->expectsOutputToContain('old-server')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->method() === 'GET');
    Http::assertSentCount(1);
});

<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Jobs\PrepareMigration;
use App\Jobs\RunMigration;
use App\Migration\Pipelines;
use App\Migration\SiteProbe;
use App\Migration\Steps\CheckCutoverReadiness;
use App\Migration\Steps\DeployTarget;
use App\Models\MigrationRun;
use App\Models\SiteMigration;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Fixtures;

/** A run with one step in the given state, as the engine would leave it. */
function runWithStep(SiteMigration $migration, RunType $type, RunStatus $runStatus, string $step, StepStatus $stepStatus, ?string $error = null): MigrationRun
{
    $run = $migration->runs()->create(['type' => $type, 'status' => $runStatus, 'user_id' => $migration->user_id]);

    $run->steps()->create(['position' => 0, 'step' => $step, 'label' => app($step)->label(), 'status' => $stepStatus, 'error' => $error, 'log' => "[10:00:00] working\n"]);

    return $run;
}

beforeEach(function () {
    $this->actingAs($this->user = User::factory()->create());
    Queue::fake();
});

// ----- before the rehearsal ------------------------------------------------

it('shows the review screen for a draft without leaking secrets', function () {
    $migration = Fixtures::migration();

    $response = $this->get(route('migrations.show', $migration))->assertOk();

    $response->assertSee(Fixtures::DOMAIN)
        ->assertSee('Nothing has been changed yet')
        ->assertSee('The DNS TTL is 3600s')
        ->assertSee('What will be copied')
        ->assertSee('acme/shop')
        ->assertSee('DB_PASSWORD')
        ->assertSee('Password protection')
        ->assertSee('storage/oauth-private.key')
        ->assertDontSee(Fixtures::DB_PASSWORD)
        ->assertDontSee(Fixtures::STRIPE_SECRET);
});

it('keeps the .env and credentials out of what is sent to the browser', function () {
    $migration = Fixtures::migration(['state' => ['target' => ['db' => ['password' => 'new-generated-password']]]]);

    $component = Livewire::test('pages::migrations.show', ['migration' => $migration]);

    $payload = json_encode($component->snapshot).$component->html();

    expect($payload)->not->toContain(Fixtures::DB_PASSWORD)
        ->not->toContain(Fixtures::STRIPE_SECRET)
        ->not->toContain('new-generated-password');
});

it('shows that the site is being read while the background job has not finished', function () {
    $migration = Fixtures::migration(['snapshot' => null, 'preflight' => ['status' => 'reading', 'requested_at' => now()->toIso8601String()]]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Reading the site from Forge')
        ->assertDontSee('What will be copied')
        ->call('startRehearsal');

    expect($migration->runs()->count())->toBe(0);
});

it('points at the queue worker when a read has been waiting for a while', function () {
    $migration = Fixtures::migration(['snapshot' => null, 'preflight' => ['status' => 'reading', 'requested_at' => now()->subMinutes(3)->toIso8601String()]]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])->assertSee('taking longer than usual');
});

it('will not start a rehearsal before the server checks have run', function () {
    $migration = Fixtures::migration(['preflight' => Fixtures::preflight(servers: false)]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Run the server checks first.')
        ->call('startRehearsal');

    expect($migration->runs()->count())->toBe(0);
    Queue::assertNotPushed(RunMigration::class);
});

it('will not start a rehearsal while a check blocks it', function () {
    $migration = Fixtures::migration(['preflight' => Fixtures::preflight(extraChecks: [
        ['key' => 'target.domain', 'level' => 'block', 'title' => 'A site for shop.example.com already exists on the new server', 'detail' => ''],
    ])]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('already exists on the new server')
        ->assertSee('1 problem marked in red must be fixed first.')
        ->call('startRehearsal');

    expect($migration->runs()->count())->toBe(0);
});

it('asks before installing the SSH key, and queues the server checks when told to', function () {
    $migration = Fixtures::migration(['preflight' => Fixtures::preflight(servers: false)]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Server checks have not been run')
        ->call('runServerChecks')
        ->assertSee('installing the SSH key and checking both servers');

    expect($migration->fresh()->preflight['servers']['status'])->toBe('running');

    Queue::assertPushed(PrepareMigration::class, fn ($job) => $job->migrationId === $migration->id && $job->servers === true);
});

it('repeats the server checks on "Check again" once they have been run, and not before', function (bool $ran) {
    $migration = Fixtures::migration(['preflight' => Fixtures::preflight(servers: $ran)]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])->call('recheck');

    // Old answers from the servers must not stay on the page beside a freshly read site.
    Queue::assertPushed(PrepareMigration::class, fn ($job) => $job->migrationId === $migration->id && $job->servers === $ran);

    expect($migration->fresh()->preflight['servers']['status'] ?? null)->toBe($ran ? 'running' : null);
})->with(['already run' => [true], 'never run' => [false]]);

it('saves the database name and user and checks again', function () {
    $migration = Fixtures::migration();

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSet('databaseName', 'shop')
        ->set('databaseName', 'shop_new')
        ->set('databaseUser', 'shop_user')
        ->call('saveDatabase')
        ->assertHasNoErrors();

    expect($migration->fresh()->option('database'))->toBe(['name' => 'shop_new', 'user' => 'shop_user']);
    Queue::assertPushed(PrepareMigration::class, fn ($job) => $job->servers === false);
});

it('rejects unsafe database names and the shared forge user', function (string $name, string $user, string $field) {
    $migration = Fixtures::migration();

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->set('databaseName', $name)
        ->set('databaseUser', $user)
        ->call('saveDatabase')
        ->assertHasErrors($field);

    expect($migration->fresh()->option('database.name'))->toBe('shop');
    Queue::assertNotPushed(PrepareMigration::class);
})->with([
    ['shop; drop', 'shop', 'databaseName'],
    ['shop`x', 'shop', 'databaseName'],
    ['shop', 'forge', 'databaseUser'],
    ['shop', 'a b', 'databaseUser'],
]);

it('starts the rehearsal with only files that were offered', function () {
    $migration = Fixtures::migration();

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->set('copyFiles', ['storage/oauth-private.key', '/etc/passwd', '../../secret'])
        ->call('startRehearsal');

    $migration->refresh();
    $run = $migration->runs()->first();

    expect($migration->status)->toBe(MigrationStatus::Rehearsing)
        ->and($migration->option('copy_files'))->toBe(['storage/oauth-private.key'])
        ->and($run->type)->toBe(RunType::Rehearsal)
        ->and($run->user_id)->toBe($this->user->id)
        ->and($run->steps()->pluck('step')->all())->toBe(Pipelines::rehearsal());

    Queue::assertPushed(RunMigration::class, fn ($job) => $job->runId === $run->id);
});

// ----- runs ----------------------------------------------------------------

it('shows a failed step with its error and log, and retries it', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsing]);
    $run = runWithStep($migration, RunType::Rehearsal, RunStatus::Failed, DeployTarget::class, StepStatus::Failed, 'The deployment failed.');

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('The rehearsal has stopped')
        ->assertSee('This step failed')
        ->assertSee('The deployment failed.')
        ->assertSee('[10:00:00] working')
        ->assertSee('Retry this step')
        ->call('retry');

    expect($run->fresh()->status)->toBe(RunStatus::Pending)
        ->and($run->steps()->first()->status)->toBe(StepStatus::Pending);

    Queue::assertPushed(RunMigration::class, fn ($job) => $job->runId === $run->id);
});

it('offers to continue past a warning and records the acknowledgement', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Finalizing]);
    $run = runWithStep($migration, RunType::Final, RunStatus::Waiting, CheckCutoverReadiness::class, StepStatus::Waiting, '[ack] The DNS TTL is 3600s.');

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('This step is waiting for you')
        ->assertSee('The DNS TTL is 3600s.')
        ->assertDontSee('[ack]')
        ->assertSeeHtml('wire:click="proceed"')
        ->call('proceed');

    expect($run->fresh()->option('acknowledged'))->toBe([CheckCutoverReadiness::class]);
    Queue::assertPushed(RunMigration::class);
});

it('does not offer to continue past a wait that cannot be acknowledged', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Finalizing]);
    runWithStep($migration, RunType::Final, RunStatus::Waiting, CheckCutoverReadiness::class, StepStatus::Waiting, 'The old site is already in maintenance mode.');

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Check again')
        ->assertDontSeeHtml('wire:click="proceed"');
});

it('stops a working run after its current step', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsing]);
    $run = runWithStep($migration, RunType::Rehearsal, RunStatus::Running, DeployTarget::class, StepStatus::Running);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Stop after this step')
        ->call('stop');

    expect($run->fresh()->status)->toBe(RunStatus::Failed);
});

it('does not offer retry on a run that was closed', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsed]);
    runWithStep($migration, RunType::Final, RunStatus::Cancelled, DeployTarget::class, StepStatus::Failed, 'The deployment failed.');

    Livewire::test('pages::migrations.show', ['migration' => $migration])->assertDontSee('Retry this step');
});

// ----- final cutover ---------------------------------------------------------

it('needs the domain typed out before the final cutover starts', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsed]);

    $component = Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Final cutover')
        ->assertSee(Fixtures::TARGET_IP.' '.Fixtures::DOMAIN.' www.'.Fixtures::DOMAIN)
        ->set('confirmFinal', 'shop.example.co')
        ->call('startFinal')
        ->assertHasErrors('confirmFinal');

    expect($migration->runs()->count())->toBe(0)
        ->and($migration->fresh()->status)->toBe(MigrationStatus::Rehearsed);

    $component->set('confirmFinal', Fixtures::DOMAIN)->set('skipDrain', true)->call('startFinal')->assertHasNoErrors();

    $run = $migration->runs()->first();

    expect($migration->fresh()->status)->toBe(MigrationStatus::Finalizing)
        ->and($run->type)->toBe(RunType::Final)
        ->and($run->option('skip_drain'))->toBeTrue();
});

it('offers abort while the cutover has stopped before going live, not rollback', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Finalizing, 'state' => ['window' => ['down_at' => now()->subMinutes(4)->toIso8601String()]]]);
    runWithStep($migration, RunType::Final, RunStatus::Failed, DeployTarget::class, StepStatus::Failed, 'Failed.');

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('The old site is in maintenance mode')
        ->assertSee('Abort and bring the old site back up')
        ->assertDontSee('Roll back to the old server')
        ->call('abort');

    expect($migration->runs()->first()->type)->toBe(RunType::Abort);
});

it('offers rollback, not abort, once the new site has started going live', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Finalizing, 'state' => ['golive' => ['started' => true]]]);
    runWithStep($migration, RunType::Final, RunStatus::Failed, DeployTarget::class, StepStatus::Failed, 'Failed.');

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Roll back to the old server')
        ->assertDontSee('Abort and bring the old site back up')
        ->call('abort');

    // The engine refuses too, whatever the page offers.
    expect($migration->runs()->where('type', RunType::Abort)->count())->toBe(0);
});

// ----- after cutover -----------------------------------------------------------

it('guides the person through DNS, certificates and the checklist after cutover', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver, 'cut_over_at' => now()]);

    $this->app->instance(SiteProbe::class, new class extends SiteProbe
    {
        public function dns(string $host): array
        {
            return $host === Fixtures::DOMAIN
                ? [['ip' => Fixtures::TARGET_IP, 'ttl' => 300]]
                : [['ip' => Fixtures::SOURCE_IP, 'ttl' => 300]];
        }
    });

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Switch DNS')
        ->assertSee(Fixtures::TARGET_IP)
        ->assertSee('Password protection')
        ->assertSee('If Cloudflare or another proxy sits in front of the site')
        ->call('checkVisitors')
        ->assertSee('Points at the new server')
        ->assertSee('Still points at the old server')
        ->call('issueCertificates');

    expect($migration->runs()->first()->type)->toBe(RunType::Certificates);
});

it('lists what a cutover left for a person to do', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver, 'cut_over_at' => now(), 'state' => [
        'target' => ['site_id' => 55],
        'warnings' => ['processes' => ['php8.4 artisan queue:work redis --queue=emails'], 'redis' => true],
        'window' => ['left_behind' => ['ready' => 0, 'delayed' => 2]],
    ]]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('would not create this background process')
        ->assertSee('php8.4 artisan queue:work redis --queue=emails')
        ->assertSee('Redis on the new server was not cleared at cutover')
        ->assertSee('2 queued or delayed jobs stayed in the old site');
});

it('warns loudly when the old site is back up after cutover', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver, 'source_alert' => 'The old site answered 200 instead of 503.']);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('The old site may be serving visitors again')
        ->assertSee('The old site answered 200 instead of 503.');
});

it('marks complete with or without disarming the old site', function (bool $disarm) {
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])->set('disarm', $disarm)->call('complete');

    $run = $migration->runs()->first();

    expect($run->type)->toBe(RunType::Complete)->and($run->option('disarm'))->toBe($disarm);
})->with([true, false]);

it('needs the domain typed out before rolling back', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver]);

    $component = Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->call('rollBack')
        ->assertHasErrors('confirmRollback');

    expect($migration->runs()->count())->toBe(0);

    $component->set('confirmRollback', Fixtures::DOMAIN)->call('rollBack');

    expect($migration->runs()->first()->type)->toBe(RunType::Rollback);
});

it('shows where the rollback dump was saved', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::RolledBack, 'state' => ['rollback' => ['dump' => '~/forge-migrator/shop-20261206-101500.sql.gz']]]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('Rolled back: the old site is live again')
        ->assertSee('~/forge-migrator/shop-20261206-101500.sql.gz')
        ->assertSee('Rehearse again');
});

// ----- discard -------------------------------------------------------------------

it('needs the domain typed out to discard once something exists on the new server', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsed, 'state' => ['target' => ['site_id' => 55]]]);

    $component = Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->call('discard')
        ->assertHasErrors('confirmDiscard');

    expect($migration->runs()->count())->toBe(0);

    $component->set('confirmDiscard', Fixtures::DOMAIN)->call('discard');

    expect($migration->runs()->first()->type)->toBe(RunType::Discard);
});

it('never offers discard for a site that has been cut over', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::CutOver, 'state' => ['target' => ['site_id' => 55]]]);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertDontSee('Discard this migration')
        ->set('confirmDiscard', Fixtures::DOMAIN)
        ->call('discard');

    expect($migration->runs()->count())->toBe(0);
});

it('lists earlier runs and can show their steps', function () {
    $migration = Fixtures::migration(['status' => MigrationStatus::Rehearsed]);
    $first = runWithStep($migration, RunType::Rehearsal, RunStatus::Cancelled, DeployTarget::class, StepStatus::Failed, 'First attempt failed.');
    runWithStep($migration, RunType::Rehearsal, RunStatus::Succeeded, DeployTarget::class, StepStatus::Done);

    Livewire::test('pages::migrations.show', ['migration' => $migration])
        ->assertSee('History')
        ->assertDontSee('First attempt failed.')
        ->call('showRun', $first->id)
        ->assertSee('First attempt failed.');
});

it('returns 404 for a migration that does not exist', function () {
    $this->get('/migrations/999')->assertNotFound();
});

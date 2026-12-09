<?php

use App\Enums\MigrationStatus;
use App\Forge\ForgeClient;
use App\Jobs\PrepareMigration;
use App\Models\SiteMigration;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Fixtures;

function fakeForgeLists(): void
{
    Http::fake([
        'forge.laravel.com/api/orgs/acme/servers?*' => Http::response(Fixtures::jsonApiList('servers', [
            ['id' => 1, 'name' => 'old-server', 'ip_address' => Fixtures::SOURCE_IP],
            ['id' => 2, 'name' => 'new-server', 'ip_address' => Fixtures::TARGET_IP],
        ])),
        'forge.laravel.com/api/orgs/acme/servers/1/sites?*' => Http::response(Fixtures::jsonApiList('sites', [
            ['id' => 11, 'name' => Fixtures::DOMAIN, 'app_type' => 'Laravel'],
            ['id' => 12, 'name' => 'static.example.com', 'app_type' => 'Static HTML'],
            // What Forge reports for most sites installed from a repository, Laravel ones included.
            ['id' => 13, 'name' => 'custom.example.com', 'app_type' => 'Custom'],
        ])),
    ]);
}

beforeEach(function () {
    $this->actingAs($this->user = User::factory()->create());
});

it('sends guests to the login page', function () {
    auth()->logout();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->get(route('migrations.create'))->assertRedirect(route('login'));
    $this->get(route('system'))->assertRedirect(route('login'));
});

it('redirects the home page to the list', function () {
    $this->get('/')->assertRedirect('/dashboard');
});

it('lists migrations in progress and hides finished ones until asked', function () {
    Fixtures::migration(['domain' => 'active.example.com', 'status' => MigrationStatus::Rehearsed]);
    Fixtures::migration(['domain' => 'done.example.com', 'status' => MigrationStatus::Completed, 'source_site_id' => 99]);

    $this->get(route('dashboard'))->assertOk()->assertSee('active.example.com')->assertDontSee('done.example.com');

    Livewire::test('pages::migrations.index')
        ->set('showFinished', true)
        ->assertSee('done.example.com');
});

it('flags a cut-over site whose old copy is back up', function () {
    Fixtures::migration(['status' => MigrationStatus::CutOver, 'source_alert' => 'The old site answered 200.']);

    Livewire::test('pages::migrations.index')->assertSee('Old site is up');
});

it('says so on the list when setup is unfinished', function () {
    config(['migrator.forge.token' => null]);
    app()->forgetInstance(ForgeClient::class);

    Livewire::test('pages::migrations.index')->assertSee('Setup is not finished');
});

it('offers servers and sites read from Forge', function () {
    fakeForgeLists();

    Livewire::test('pages::migrations.create')
        ->assertSee('old-server')
        ->assertSee('new-server')
        ->set('sourceServerId', 1)
        ->assertSee(Fixtures::DOMAIN)
        ->assertSee('static.example.com — not a Laravel site (Static HTML)')
        ->assertSee('custom.example.com')
        ->assertDontSee('custom.example.com — not a Laravel site');
});

it('starts each list with an empty option that can be chosen, so the browser does not show the first entry as chosen', function () {
    fakeForgeLists();

    // A disabled placeholder is passed over by the browser while the value is null, and it shows
    // the first server or site instead — which the page never hears about.
    Livewire::test('pages::migrations.create')
        ->assertSeeHtml('<option value="" class="placeholder">Choose a server first</option>')
        ->assertDontSeeHtml('disabled selected class="placeholder"')
        ->set('sourceServerId', 1)
        ->assertSeeHtml('<option value="" class="placeholder">Choose a site…</option>')
        ->assertDontSeeHtml('disabled selected class="placeholder"')
        // Picking the empty option again is the same as choosing nothing.
        ->set('siteId', '')
        ->assertSet('siteId', null)
        ->set('targetServerId', 2)
        ->call('create')
        ->assertHasErrors('siteId');

    expect(SiteMigration::count())->toBe(0);
});

it('creates a draft and queues the read of the site without touching Forge further', function () {
    fakeForgeLists();
    Queue::fake();

    Livewire::test('pages::migrations.create')
        ->set('sourceServerId', 1)
        ->set('siteId', 11)
        ->set('targetServerId', 2)
        ->call('create')
        ->assertHasNoErrors()
        ->assertRedirect(route('migrations.show', SiteMigration::first()));

    $migration = SiteMigration::first();

    expect($migration->status)->toBe(MigrationStatus::Draft)
        ->and($migration->domain)->toBe(Fixtures::DOMAIN)
        ->and($migration->user_id)->toBe($this->user->id)
        ->and($migration->source_server_name)->toBe('old-server')
        ->and($migration->target_server_name)->toBe('new-server')
        ->and($migration->option('target_ip'))->toBe(Fixtures::TARGET_IP)
        ->and($migration->preflight['status'])->toBe('reading');

    Queue::assertPushed(PrepareMigration::class, fn ($job) => $job->migrationId === $migration->id && $job->servers === false);

    // Only the two list reads: creating a draft changes nothing on Forge.
    Http::assertSentCount(2);
});

it('refuses the same server as source and target', function () {
    fakeForgeLists();
    Queue::fake();

    Livewire::test('pages::migrations.create')
        ->set('sourceServerId', 1)
        ->set('siteId', 11)
        ->set('targetServerId', 1)
        ->call('create')
        ->assertHasErrors('targetServerId');

    expect(SiteMigration::count())->toBe(0);
});

it('refuses a second migration for a site that already has one under way', function () {
    fakeForgeLists();
    Queue::fake();
    Fixtures::migration(['status' => MigrationStatus::Rehearsed]);

    Livewire::test('pages::migrations.create')
        ->set('sourceServerId', 1)
        ->set('siteId', 11)
        ->assertSee('already has a migration under way')
        ->set('targetServerId', 2)
        ->call('create')
        ->assertHasErrors('siteId');

    expect(SiteMigration::count())->toBe(1);
});

it('allows a new migration once the earlier one was discarded', function () {
    fakeForgeLists();
    Queue::fake();
    Fixtures::migration(['status' => MigrationStatus::Discarded]);

    Livewire::test('pages::migrations.create')
        ->set('sourceServerId', 1)
        ->set('siteId', 11)
        ->set('targetServerId', 2)
        ->call('create')
        ->assertHasNoErrors();

    expect(SiteMigration::count())->toBe(2);
});

it('shows Forge errors instead of failing', function () {
    Http::fake(['forge.laravel.com/*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    Livewire::test('pages::migrations.create')->assertSee('Forge could not be reached');
});

it('explains what to do when Forge is not configured', function () {
    config(['migrator.forge.token' => null]);
    app()->forgetInstance(ForgeClient::class);

    Livewire::test('pages::migrations.create')->assertSee('Forge is not connected');
});

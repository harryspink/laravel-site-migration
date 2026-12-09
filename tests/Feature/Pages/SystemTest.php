<?php

use App\Forge\ForgeClient;
use App\Models\User;
use App\Ssh\Ssh;
use App\Ssh\SshKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\Support\Fixtures;

beforeEach(function () {
    $this->actingAs(User::factory()->create());

    $this->keyDirectory = storage_path('framework/testing/keys-'.uniqid());
    config(['migrator.ssh.key_path' => $this->keyDirectory.'/id_ed25519']);
    app()->forgetInstance(SshKey::class);
    app()->forgetInstance(Ssh::class);
});

afterEach(fn () => File::deleteDirectory($this->keyDirectory));

it('shows the state of Forge, the key and the background work without revealing the token', function () {
    File::ensureDirectoryExists($this->keyDirectory);
    File::put($this->keyDirectory.'/id_ed25519', 'PRIVATE KEY MATERIAL');
    File::put($this->keyDirectory.'/id_ed25519.pub', 'ssh-ed25519 AAAAC3Nza forge-migrator');
    Cache::put('migrator:scheduler-seen', now()->subMinutes(2)->toIso8601String());

    $this->get(route('system'))
        ->assertOk()
        ->assertSee('token set')
        ->assertSee('acme')
        ->assertSee('ssh-ed25519 AAAAC3Nza forge-migrator')
        ->assertSee('last ran 2 minutes ago')
        ->assertSee('has never answered')
        ->assertSee('queue:work --timeout=7200')
        ->assertDontSee('test-token')
        ->assertDontSee('PRIVATE KEY MATERIAL');
});

it('tests the Forge connection on request', function () {
    Http::fake([
        'forge.laravel.com/api/user' => Http::response(['data' => ['id' => '1', 'type' => 'users', 'attributes' => ['name' => 'Deploy Bot']]]),
        'forge.laravel.com/api/orgs' => Http::response(Fixtures::jsonApiList('organizations', [['id' => 1, 'slug' => 'acme']])),
        'forge.laravel.com/api/orgs/acme/servers?*' => Http::response(Fixtures::jsonApiList('servers', [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']])),
    ]);

    Livewire::test('pages::system')
        ->call('testForge')
        ->assertSee('Signed in as Deploy Bot')
        ->assertSee('has 2 servers');
});

it('names the organisations the token can see when the configured one is wrong', function () {
    Http::fake([
        'forge.laravel.com/api/user' => Http::response(['data' => ['id' => '1', 'type' => 'users', 'attributes' => ['name' => 'Deploy Bot']]]),
        'forge.laravel.com/api/orgs' => Http::response(Fixtures::jsonApiList('organizations', [['id' => 1, 'slug' => 'acme-ltd']])),
        'forge.laravel.com/api/orgs/acme/servers?*' => Http::response(['message' => 'Not found.'], 404),
    ]);

    Livewire::test('pages::system')
        ->call('testForge')
        ->assertSee('Not found.')
        ->assertSee('Organisations this token can see: acme-ltd');
});

it('says what to set when Forge is not configured', function () {
    config(['migrator.forge.token' => null]);
    app()->forgetInstance(ForgeClient::class);

    Livewire::test('pages::system')->assertSee('not set')->assertSee('FORGE_API_TOKEN=');
});

it('generates the key when there is none', function () {
    Process::fake(function ($process) {
        $path = collect($process->command)->last();
        File::put($path, 'PRIVATE');
        File::put($path.'.pub', 'ssh-ed25519 NEWKEY forge-migrator');

        return Process::result();
    });

    Livewire::test('pages::system')
        ->assertSee('missing')
        ->call('generateKey')
        ->assertSee('ssh-ed25519 NEWKEY forge-migrator');

    Process::assertRan(fn ($process) => $process->command[0] === 'ssh-keygen' && in_array('ed25519', $process->command, true));
});

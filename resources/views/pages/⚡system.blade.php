<?php

use App\Enums\RunStatus;
use App\Forge\ForgeClient;
use App\Forge\ForgeDirectory;
use App\Models\MigrationRun;
use App\Ssh\SshKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('System')] class extends Component {
    /** @var array{ok: bool, message: string, organizations?: array<int, string>}|null */
    public ?array $forge = null;

    #[Computed]
    public function forgeConfigured(): bool
    {
        return app(ForgeClient::class)->isConfigured();
    }

    #[Computed]
    public function keyExists(): bool
    {
        return app(SshKey::class)->exists();
    }

    #[Computed]
    public function publicKey(): ?string
    {
        return $this->keyExists ? app(SshKey::class)->publicKey() : null;
    }

    #[Computed]
    public function schedulerSeen(): ?Carbon
    {
        $seen = Cache::get('migrator:scheduler-seen');

        return $seen ? Carbon::parse($seen) : null;
    }

    #[Computed]
    public function workerSeen(): ?Carbon
    {
        $seen = Cache::get('migrator:worker-seen');

        return $seen ? Carbon::parse($seen) : null;
    }

    #[Computed]
    public function runInProgress(): bool
    {
        return MigrationRun::where('status', RunStatus::Running)->exists();
    }

    public function testForge(): void
    {
        $forge = app(ForgeClient::class);
        $organizations = [];

        try {
            $user = $forge->user();
            $organizations = collect($forge->organizations())->pluck('slug')->filter()->values()->all();

            app(ForgeDirectory::class)->forget();
            $servers = app(ForgeDirectory::class)->servers();

            $this->forge = [
                'ok' => true,
                'message' => sprintf(
                    'Signed in as %s. Organisation "%s" has %d %s.',
                    $user['name'] ?? $user['email'] ?? 'an unnamed user',
                    $forge->organization(),
                    count($servers),
                    str('server')->plural(count($servers)),
                ),
            ];
        } catch (Throwable $e) {
            $this->forge = ['ok' => false, 'message' => $e->getMessage(), 'organizations' => $organizations];
        }
    }

    public function generateKey(): void
    {
        app(SshKey::class)->generate();

        unset($this->keyExists, $this->publicKey);
    }
}; ?>

@php
    $card = 'rounded-xl border border-zinc-200 px-5 py-4 dark:border-zinc-700';
    $fresh = fn (?Carbon $seen) => $seen && $seen->gt(now()->subMinutes(12));
@endphp

<section class="mx-auto w-full max-w-3xl space-y-6">
    <div>
        <flux:heading size="xl" level="1">System</flux:heading>
        <flux:subheading size="lg">What the tool needs in order to work.</flux:subheading>
    </div>

    {{-- Forge --}}
    <div class="{{ $card }}">
        <div class="flex flex-wrap items-center gap-3">
            <flux:heading size="lg">Forge</flux:heading>
            <flux:badge size="sm" :color="$this->forgeConfigured ? 'green' : 'red'">{{ $this->forgeConfigured ? 'token set' : 'not set' }}</flux:badge>
        </div>

        @if ($this->forgeConfigured)
            <flux:text class="mt-1">
                Organisation: <strong>{{ config('migrator.forge.organization') }}</strong>.
                The token is read from FORGE_API_TOKEN in the tool's .env and is never shown here.
            </flux:text>

            <div class="mt-4">
                <flux:button icon="arrow-path" wire:click="testForge">Test the connection</flux:button>
            </div>

            @if ($forge)
                <flux:callout class="mt-4" :variant="$forge['ok'] ? 'success' : 'danger'" :icon="$forge['ok'] ? 'check-circle' : 'x-circle'">
                    <flux:callout.text>
                        {{ $forge['message'] }}
                        @if (! $forge['ok'] && ($forge['organizations'] ?? []) !== [])
                            Organisations this token can see: {{ implode(', ', $forge['organizations']) }}.
                        @endif
                    </flux:callout.text>
                </flux:callout>
            @endif
        @else
            <flux:text class="mt-1">
                Add these to the tool's .env file, then reload this page. Create the token in Forge under your account's API settings;
                it needs to read and manage servers, sites, databases, deployments, certificates, scheduled jobs, background processes and SSH keys.
            </flux:text>
            <pre class="mt-3 overflow-x-auto rounded-lg bg-zinc-50 p-3 text-sm text-zinc-800 dark:bg-zinc-900 dark:text-zinc-200">FORGE_API_TOKEN=…
FORGE_ORGANIZATION=your-organisation-slug</pre>
        @endif
    </div>

    {{-- SSH key --}}
    <div class="{{ $card }}">
        <div class="flex flex-wrap items-center gap-3">
            <flux:heading size="lg">SSH key</flux:heading>
            <flux:badge size="sm" :color="$this->keyExists ? 'green' : 'red'">{{ $this->keyExists ? 'ready' : 'missing' }}</flux:badge>
        </div>

        <flux:text class="mt-1">
            The tool logs in to servers with its own key. It adds the public half to a server through Forge the first time a migration needs that server
            (named "{{ config('migrator.ssh.key_name') }}" in the server's SSH keys). The private half never leaves this server.
        </flux:text>

        @if ($this->publicKey)
            <div class="mt-4">
                <flux:input readonly copyable :value="$this->publicKey" label="Public key" />
            </div>
        @else
            <div class="mt-4">
                <flux:button variant="primary" icon="key" wire:click="generateKey">Generate the key</flux:button>
            </div>
        @endif
    </div>

    {{-- Background work --}}
    <div class="{{ $card }}">
        <flux:heading size="lg">Background work</flux:heading>
        <flux:text class="mt-1">
            Migrations run on a queue worker, and a scheduled check watches sites that have been cut over. Both must be running on the tool's own site.
        </flux:text>

        <dl class="mt-4 space-y-3 text-sm">
            <div class="flex flex-wrap items-center gap-3">
                <dt class="w-32 font-medium text-zinc-800 dark:text-white">Scheduler</dt>
                <dd class="flex items-center gap-2 text-zinc-500 dark:text-zinc-400">
                    <flux:badge size="sm" :color="$fresh($this->schedulerSeen) ? 'green' : 'amber'">{{ $fresh($this->schedulerSeen) ? 'running' : 'not seen' }}</flux:badge>
                    {{ $this->schedulerSeen ? 'last ran '.$this->schedulerSeen->diffForHumans() : 'has never run' }}
                </dd>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <dt class="w-32 font-medium text-zinc-800 dark:text-white">Queue worker</dt>
                <dd class="flex items-center gap-2 text-zinc-500 dark:text-zinc-400">
                    <flux:badge size="sm" :color="$fresh($this->workerSeen) ? 'green' : 'amber'">{{ $fresh($this->workerSeen) ? 'running' : 'not seen' }}</flux:badge>
                    {{ $this->workerSeen ? 'last answered '.$this->workerSeen->diffForHumans() : 'has never answered' }}
                    @if (! $fresh($this->workerSeen) && $this->runInProgress)
                        — it is busy with a migration, which is normal
                    @endif
                </dd>
            </div>
        </dl>

        <flux:text class="mt-4">In Forge, on the tool's site: switch on the Laravel scheduler, and add a background process with this command.</flux:text>
        <pre class="mt-3 overflow-x-auto rounded-lg bg-zinc-50 p-3 text-sm text-zinc-800 dark:bg-zinc-900 dark:text-zinc-200">php artisan queue:work --timeout=7200 --sleep=1</pre>
        <flux:text class="mt-3">
            Give the process a stop wait of at least 60 seconds, and do not restart it while a migration is running:
            a run interrupted mid-step is marked as stopped and has to be continued by hand.
        </flux:text>
    </div>

    {{-- Limits --}}
    <div class="{{ $card }}">
        <flux:heading size="lg">Limits</flux:heading>
        <dl class="mt-3 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
            @foreach ([
                'Forge requests a minute' => config('migrator.forge.requests_per_minute'),
                'Longest database copy' => round(config('migrator.timeouts.database_copy') / 60).' minutes',
                'Longest deployment' => round(config('migrator.timeouts.deployment') / 60).' minutes',
                'Wait for queues to drain' => round(config('migrator.timeouts.queue_drain') / 60).' minutes',
                'DNS TTL warned about above' => config('migrator.max_dns_ttl').' seconds',
                'Run marked as stopped after' => round(config('migrator.timeouts.stale_run') / 60).' minutes without a sign of life',
            ] as $label => $value)
                <div class="flex justify-between gap-4 border-b border-zinc-100 py-1.5 dark:border-zinc-700/60">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                    <dd class="font-medium text-zinc-800 dark:text-white">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
        <flux:text class="mt-3">These are set in config/migrator.php.</flux:text>
    </div>
</section>

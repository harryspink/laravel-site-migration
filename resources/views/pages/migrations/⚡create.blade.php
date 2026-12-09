<?php

use App\Enums\MigrationStatus;
use App\Forge\ForgeClient;
use App\Forge\ForgeDirectory;
use App\Jobs\PrepareMigration;
use App\Models\SiteMigration;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('New migration')] class extends Component {
    public ?int $sourceServerId = null;

    public ?int $siteId = null;

    public ?int $targetServerId = null;

    /** Set when Forge could not be reached. */
    public ?string $forgeError = null;

    #[Computed]
    public function configured(): bool
    {
        return app(ForgeClient::class)->isConfigured();
    }

    /** @return array<int, array<string, mixed>> */
    #[Computed]
    public function servers(): array
    {
        if (! $this->configured) {
            return [];
        }

        try {
            return app(ForgeDirectory::class)->servers();
        } catch (Throwable $e) {
            $this->forgeError = $e->getMessage();

            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    #[Computed]
    public function sites(): array
    {
        if (! $this->sourceServerId) {
            return [];
        }

        try {
            return app(ForgeDirectory::class)->sites($this->sourceServerId);
        } catch (Throwable $e) {
            $this->forgeError = $e->getMessage();

            return [];
        }
    }

    /** The migration already under way for the chosen site, if there is one. */
    #[Computed]
    public function existing(): ?SiteMigration
    {
        if (! $this->siteId) {
            return null;
        }

        return SiteMigration::query()
            ->select(['id', 'domain', 'status', 'target_server_name'])
            ->where('source_site_id', $this->siteId)
            ->whereNotIn('status', [MigrationStatus::Completed, MigrationStatus::Discarded])
            ->first();
    }

    public function updatedSourceServerId(): void
    {
        $this->siteId = null;

        if ($this->targetServerId === $this->sourceServerId) {
            $this->targetServerId = null;
        }

        unset($this->sites, $this->existing);
    }

    public function refreshLists(): void
    {
        app(ForgeDirectory::class)->forget($this->sourceServerId);
        $this->forgeError = null;

        unset($this->servers, $this->sites);
    }

    public function create(): void
    {
        $servers = collect($this->servers)->keyBy('id');
        $sites = collect($this->sites)->keyBy('id');

        $this->validate([
            'sourceServerId' => ['required', 'integer', 'in:'.$servers->keys()->implode(',')],
            'siteId' => ['required', 'integer', 'in:'.$sites->keys()->implode(',')],
            'targetServerId' => ['required', 'integer', 'different:sourceServerId', 'in:'.$servers->keys()->implode(',')],
        ], [
            'sourceServerId.*' => 'Choose the server the site is on now.',
            'siteId.*' => 'Choose a site.',
            'targetServerId.different' => 'The new server must be a different server.',
            'targetServerId.*' => 'Choose the server the site should move to.',
        ]);

        if ($this->existing) {
            $this->addError('siteId', 'A migration for this site is already under way.');

            return;
        }

        $source = $servers[$this->sourceServerId];
        $target = $servers[$this->targetServerId];
        $site = $sites[$this->siteId];

        $migration = SiteMigration::create([
            'user_id' => Auth::id(),
            'status' => MigrationStatus::Draft,
            'domain' => $site['name'],
            'source_server_id' => $source['id'],
            'source_server_name' => $source['name'],
            'source_site_id' => $site['id'],
            'target_server_id' => $target['id'],
            'target_server_name' => $target['name'],
            'options' => [
                'source_ip' => $source['ip_address'] ?? null,
                'target_ip' => $target['ip_address'] ?? null,
            ],
        ]);

        // Reads the site from Forge and runs the checks that need no server login. Changes nothing.
        PrepareMigration::request($migration);

        $this->redirectRoute('migrations.show', $migration, navigate: true);
    }
}; ?>

<section class="mx-auto w-full max-w-3xl">
    <div class="mb-6">
        <flux:heading size="xl" level="1">New migration</flux:heading>
        <flux:subheading size="lg">Choose a site and the server it should move to. Nothing is changed until you start the rehearsal.</flux:subheading>
    </div>

    @if (! $this->configured)
        <flux:callout variant="warning" icon="exclamation-triangle">
            <flux:callout.heading>Forge is not connected</flux:callout.heading>
            <flux:callout.text>
                Set FORGE_API_TOKEN and FORGE_ORGANIZATION in the tool's .env file.
                <flux:callout.link :href="route('system')" wire:navigate>Open the System page</flux:callout.link>
            </flux:callout.text>
        </flux:callout>
    @else
        @php($servers = $this->servers)
        @php($sites = $this->sites)

        {{-- Read through $this: the lists above may have set it during this render. --}}
        @if ($this->forgeError)
            <flux:callout variant="danger" icon="x-circle" class="mb-6">
                <flux:callout.heading>Forge could not be reached</flux:callout.heading>
                <flux:callout.text>{{ $this->forgeError }}</flux:callout.text>
            </flux:callout>
        @endif

        <form wire:submit="create" class="space-y-6">
            {{--
                Each list starts with an ordinary empty option, not Flux's `placeholder`. Flux renders that one
                disabled; while nothing is chosen the value is null, which matches no option, so the browser
                would show the first site or server as chosen without the page ever being told.
            --}}
            <flux:select wire:model.live="sourceServerId" label="Current server">
                <option value="" class="placeholder">Choose a server…</option>
                @foreach ($servers as $server)
                    <flux:select.option :value="$server['id']">{{ $server['name'] }} — {{ $server['ip_address'] ?? 'no IP' }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="siteId" label="Site" :disabled="! $sourceServerId" wire:key="sites-{{ $sourceServerId }}">
                <option value="" class="placeholder">{{ $sourceServerId ? 'Choose a site…' : 'Choose a server first' }}</option>
                @foreach ($sites as $site)
                    @php($other = \App\Migration\Preflight::otherApplication($site))
                    <flux:select.option :value="$site['id']" :disabled="$other !== null">
                        {{ $site['name'] }}{{ $other ? ' — not a Laravel site ('.$other.')' : '' }}
                    </flux:select.option>
                @endforeach
            </flux:select>

            @if ($this->existing)
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <flux:callout.heading>This site already has a migration under way</flux:callout.heading>
                    <flux:callout.text>
                        To {{ $this->existing->target_server_name }}, status "{{ $this->existing->status->label() }}".
                        <flux:callout.link :href="route('migrations.show', $this->existing)" wire:navigate>Open it</flux:callout.link>
                    </flux:callout.text>
                </flux:callout>
            @endif

            <flux:select wire:model.live="targetServerId" label="New server">
                <option value="" class="placeholder">Choose a server…</option>
                @foreach ($servers as $server)
                    @if ($server['id'] !== $sourceServerId)
                        <flux:select.option :value="$server['id']">{{ $server['name'] }} — {{ $server['ip_address'] ?? 'no IP' }}</flux:select.option>
                    @endif
                @endforeach
            </flux:select>

            <div class="flex items-center gap-3">
                <flux:button variant="primary" type="submit" :disabled="(bool) $this->existing">Read the site and check it</flux:button>
                <flux:button variant="ghost" icon="arrow-path" wire:click="refreshLists">Reload from Forge</flux:button>
            </div>

            <flux:text size="sm">
                The next screen shows what will be copied, what has to be done by hand, and anything that would stop the migration.
                Reading the site takes around ten seconds.
            </flux:text>
        </form>
    @endif
</section>

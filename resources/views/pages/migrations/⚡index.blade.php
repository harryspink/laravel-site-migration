<?php

use App\Enums\MigrationStatus;
use App\Forge\ForgeClient;
use App\Models\SiteMigration;
use App\Ssh\SshKey;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Migrations')] class extends Component {
    public bool $showFinished = false;

    /** @return Collection<int, SiteMigration> */
    #[Computed]
    public function migrations(): Collection
    {
        return SiteMigration::query()
            // The snapshot and state columns are large and encrypted; a list does not need them.
            ->select(['id', 'user_id', 'status', 'domain', 'source_server_name', 'target_server_name', 'source_alert', 'created_at', 'updated_at'])
            ->with(['user:id,name', 'lastRun'])
            ->when(! $this->showFinished, fn ($query) => $query->whereNotIn('status', [MigrationStatus::Completed, MigrationStatus::Discarded]))
            ->latest('updated_at')
            ->get();
    }

    #[Computed]
    public function finishedCount(): int
    {
        return SiteMigration::whereIn('status', [MigrationStatus::Completed, MigrationStatus::Discarded])->count();
    }

    /** @return array<int, string> */
    #[Computed]
    public function setupProblems(): array
    {
        $problems = [];

        if (! app(ForgeClient::class)->isConfigured()) {
            $problems[] = 'The Forge API token or organisation is not set.';
        }

        if (! app(SshKey::class)->exists()) {
            $problems[] = 'The tool\'s SSH key has not been generated.';
        }

        return $problems;
    }
}; ?>

<section class="mx-auto w-full max-w-6xl" wire:poll.10s>
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Migrations</flux:heading>
            <flux:subheading size="lg">Move a site from one Forge server to another.</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" :href="route('migrations.create')" wire:navigate>New migration</flux:button>
    </div>

    @if ($this->setupProblems !== [])
        <flux:callout variant="warning" icon="exclamation-triangle" class="mb-6">
            <flux:callout.heading>Setup is not finished</flux:callout.heading>
            <flux:callout.text>
                {{ implode(' ', $this->setupProblems) }}
                <flux:callout.link :href="route('system')" wire:navigate>Open the System page</flux:callout.link>
            </flux:callout.text>
        </flux:callout>
    @endif

    @if ($this->migrations->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 p-10 text-center dark:border-zinc-600">
            <flux:heading>{{ $showFinished ? 'No migrations yet' : 'No migrations in progress' }}</flux:heading>
            <flux:text class="mt-2">Start one by choosing a site and the server it should move to.</flux:text>
        </div>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>Site</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Last run</flux:table.column>
                <flux:table.column>Updated</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->migrations as $migration)
                    <flux:table.row :key="$migration->id">
                        <flux:table.cell variant="strong">
                            <flux:link :href="route('migrations.show', $migration)" wire:navigate>{{ $migration->domain }}</flux:link>
                            <div class="mt-0.5 text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ $migration->source_server_name }} → {{ $migration->target_server_name }}</div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$migration->status->color()">{{ $migration->status->label() }}</flux:badge>
                            @if ($migration->source_alert)
                                <flux:badge size="sm" color="red" icon="exclamation-triangle">Old site is up</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($run = $migration->lastRun)
                                {{ $run->type->label() }}
                                <flux:badge size="sm" :color="$run->status->color()" inset="top bottom">{{ $run->status->value }}</flux:badge>
                            @else
                                —
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ $migration->updated_at->diffForHumans() }}
                            @if ($migration->user)
                                <div class="mt-0.5 text-xs text-zinc-400">{{ $migration->user->name }}</div>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif

    @if ($this->finishedCount > 0)
        <div class="mt-6">
            <flux:checkbox wire:model.live="showFinished" label="Show completed and discarded migrations ({{ $this->finishedCount }})" />
        </div>
    @endif
</section>

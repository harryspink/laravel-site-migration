<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Forge\ForgeClient;
use App\Jobs\PrepareMigration;
use App\Migration\MigrationRunner;
use App\Migration\MigrationSummary;
use App\Migration\Preflight;
use App\Migration\SiteProbe;
use App\Migration\Steps\ImportTrialDatabase;
use App\Migration\TrafficCheck;
use App\Models\MigrationRun;
use App\Models\SiteMigration;
use App\Ssh\RemoteApp;
use App\Ssh\SitePaths;
use App\Ssh\Ssh;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Migration')] class extends Component {
    public SiteMigration $migration;

    /** The run whose steps are shown; the newest one when null. */
    public ?int $runId = null;

    public string $databaseName = '';

    public string $databaseUser = '';

    /** @var array<int, string> */
    public array $copyFiles = [];

    public string $confirmFinal = '';

    public string $confirmRollback = '';

    public string $confirmDiscard = '';

    public bool $skipDrain = false;

    public bool $disarm = true;

    /** @var array<int, array{name: string, ips: array<int, string>, ttl: int, front: string, reaches: ?bool, answer: ?string}>|null */
    public ?array $dns = null;

    public function mount(SiteMigration $migration): void
    {
        $this->migration = $migration;
        $this->copyFiles = (array) $migration->option('copy_files', []);
        $this->syncForm();
    }

    public function hydrate(): void
    {
        $this->syncForm();
    }

    // ----- what the page shows ------------------------------------------

    /** @return array<string, mixed> */
    #[Computed]
    public function preflight(): array
    {
        $preflight = $this->migration->preflight ?? [];
        $servers = (array) ($preflight['servers'] ?? []);
        $order = ['block' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];

        $checks = collect($preflight['api'] ?? [])
            ->merge($servers['checks'] ?? [])
            ->sortBy(fn (array $check) => $order[$check['level']] ?? 9)
            ->values();

        $status = $preflight['status'] ?? 'reading';
        $working = $status === 'reading' || ($servers['status'] ?? null) === 'running';
        $requested = isset($preflight['requested_at']) ? \Illuminate\Support\Carbon::parse($preflight['requested_at']) : null;

        return [
            'status' => $status,
            'error' => $preflight['error'] ?? null,
            'checks' => $checks->all(),
            'blocks' => $checks->where('level', 'block')->count(),
            'warnings' => $checks->where('level', 'warn')->count(),
            'servers' => $servers['status'] ?? null,
            'servers_error' => $servers['error'] ?? null,
            'untracked_files' => (array) ($servers['untracked_files'] ?? []),
            'working' => $working,
            'slow' => $working && $requested && $requested->lt(now()->subSeconds(45)),
        ];
    }

    /**
     * Why the first rehearsal cannot start yet.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function rehearsalBlockers(): array
    {
        $preflight = $this->preflight;

        return array_values(array_filter([
            $preflight['status'] === 'reading' ? 'The site is still being read from Forge.' : null,
            $preflight['status'] === 'failed' ? 'The site could not be read from Forge.' : null,
            $preflight['blocks'] > 0 ? $preflight['blocks'].' '.str('problem')->plural($preflight['blocks']).' marked in red must be fixed first.' : null,
            $preflight['servers'] === 'running' ? 'The server checks are still running.' : null,
            $preflight['status'] === 'ready' && ! in_array($preflight['servers'], ['done', 'running'], true) ? 'Run the server checks first.' : null,
        ]));
    }

    #[Computed]
    public function run(): ?MigrationRun
    {
        $selected = $this->runId
            ? $this->migration->runs()->with(['steps', 'user:id,name'])->whereKey($this->runId)->first()
            : null;

        return $selected ?? $this->migration->runs()->with(['steps', 'user:id,name'])->first();
    }

    /** @return Collection<int, MigrationRun> */
    #[Computed]
    public function history(): Collection
    {
        return $this->migration->runs()->with('user:id,name')->get();
    }

    /**
     * Which kinds of run may start right now.
     *
     * @return array<string, bool>
     */
    #[Computed]
    public function available(): array
    {
        $runner = app(MigrationRunner::class);

        return collect(RunType::cases())
            ->mapWithKeys(fn (RunType $type) => [$type->value => $runner->blockedReason($this->migration, $type) === null])
            ->all();
    }

    /** Something is working in the background, so the page should refresh quickly. */
    #[Computed]
    public function busy(): bool
    {
        if ($this->migration->runs()->whereIn('status', [RunStatus::Pending, RunStatus::Running])->exists()) {
            return true;
        }

        return $this->migration->status === MigrationStatus::Draft && $this->preflight['working'];
    }

    /** @return array{rehearsal: array<int, array{label: string, value: string}>, final: array<int, array{label: string, value: string}>}|null */
    #[Computed]
    public function copied(): ?array
    {
        $snapshot = $this->migration->snapshot;

        return $snapshot ? MigrationSummary::copied($snapshot, (array) $this->migration->option('database', [])) : null;
    }

    /** @return array<int, array{key: string, from: string, to: string}> */
    #[Computed]
    public function envChanges(): array
    {
        $snapshot = $this->migration->snapshot;

        return $snapshot ? MigrationSummary::envChanges($snapshot, (array) $this->migration->option('database', [])) : [];
    }

    /** @return array<int, string> */
    #[Computed]
    public function manualItems(): array
    {
        $snapshot = $this->migration->snapshot;

        return $snapshot ? Preflight::manualItems($snapshot) : [];
    }

    /**
     * Every name the site answers to.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function names(): array
    {
        return collect($this->migration->snap('domains', []))
            ->pluck('name')
            ->prepend($this->migration->domain)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** How long the last trial copy of the database took, in seconds. */
    #[Computed]
    public function trialCopySeconds(): ?int
    {
        $step = \App\Models\MigrationStep::query()
            ->whereIn('migration_run_id', $this->migration->runs()->where('type', RunType::Rehearsal)->select('id'))
            ->where('step', ImportTrialDatabase::class)
            ->whereNotNull('finished_at')
            ->latest('id')
            ->first();

        return $step?->started_at ? (int) abs($step->started_at->diffInSeconds($step->finished_at)) : null;
    }

    /** Has this migration created anything on the new server? */
    #[Computed]
    public function hasTargetResources(): bool
    {
        return (bool) ($this->migration->stateGet('target.site_id') || $this->migration->stateGet('target.database_id') || $this->migration->stateGet('intent'));
    }

    // ----- before the rehearsal -------------------------------------------

    /**
     * Read the site again. Once the server checks have been run they are
     * repeated too: left alone, their old answers would stay on the page
     * next to fresh ones and describe a site that has since changed.
     */
    public function recheck(): void
    {
        if ($this->migration->status === MigrationStatus::Draft) {
            $ranBefore = in_array($this->migration->preflight['servers']['status'] ?? null, ['done', 'failed'], true);

            PrepareMigration::request($this->migration, servers: $ranBefore);
        }

        $this->reload();
    }

    /** Installs the tool's SSH key on both servers through Forge, then logs in to compare them. */
    public function runServerChecks(): void
    {
        if ($this->migration->status === MigrationStatus::Draft) {
            PrepareMigration::request($this->migration, servers: true);
        }

        $this->reload();
    }

    public function saveDatabase(): void
    {
        if ($this->migration->status !== MigrationStatus::Draft) {
            return;
        }

        $this->validate([
            'databaseName' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'databaseUser' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_]+$/', 'not_in:forge,root'],
        ], [
            'databaseName.regex' => 'Use letters, numbers, dashes and underscores only.',
            'databaseUser.regex' => 'Use letters, numbers and underscores only.',
            'databaseUser.not_in' => 'Choose a user for this site alone; "forge" and "root" are shared by the whole server.',
        ]);

        $options = $this->migration->options ?? [];
        $options['database'] = ['name' => $this->databaseName, 'user' => $this->databaseUser];
        $this->migration->update(['options' => $options]);

        // The name-clash checks depend on these.
        PrepareMigration::request($this->migration);

        $this->reload();
    }

    // ----- runs -----------------------------------------------------------

    public function startRehearsal(): void
    {
        if ($this->migration->status === MigrationStatus::Draft) {
            if ($this->rehearsalBlockers !== []) {
                Flux::toast(variant: 'danger', text: $this->rehearsalBlockers[0]);

                return;
            }

            $options = $this->migration->options ?? [];
            $options['copy_files'] = array_values(array_intersect($this->copyFiles, $this->preflight['untracked_files']));
            $this->migration->update(['options' => $options]);
        }

        $this->launch(RunType::Rehearsal);
    }

    public function startFinal(): void
    {
        if (! $this->confirmed('confirmFinal')) {
            return;
        }

        $this->launch(RunType::Final, ['skip_drain' => $this->skipDrain]);
    }

    public function abort(): void
    {
        $this->launch(RunType::Abort);
    }

    public function rollBack(): void
    {
        if (! $this->confirmed('confirmRollback')) {
            return;
        }

        $this->launch(RunType::Rollback);
    }

    public function issueCertificates(): void
    {
        $this->launch(RunType::Certificates);
    }

    public function complete(): void
    {
        $this->launch(RunType::Complete, ['disarm' => $this->disarm]);
    }

    public function discard(): void
    {
        if ($this->hasTargetResources && ! $this->confirmed('confirmDiscard')) {
            return;
        }

        $this->launch(RunType::Discard);
    }

    /** Run the failed or paused step again. */
    public function retry(): void
    {
        $this->continueRun(acknowledge: false);
    }

    /** Carry on past a warning the step raised. */
    public function proceed(): void
    {
        $this->continueRun(acknowledge: true);
    }

    public function stop(): void
    {
        if ($run = $this->migration->runs()->whereIn('status', [RunStatus::Pending, RunStatus::Running])->first()) {
            app(MigrationRunner::class)->stop($run);
        }

        $this->reload();
    }

    public function showRun(?int $id): void
    {
        $this->runId = $id;

        unset($this->run);
    }

    // ----- after cutover --------------------------------------------------

    /**
     * Where does each name lead now? DNS answers that for a name that points
     * straight at a server. Behind Cloudflare or another proxy it cannot, so
     * a test file on the new server is requested through the name instead.
     */
    public function checkVisitors(): void
    {
        $probe = app(SiteProbe::class);
        $old = $this->migration->option('source_ip');
        $new = $this->migration->option('target_ip');

        $rows = collect($this->names)->map(function (string $name) use ($probe, $old, $new) {
            $records = $probe->dns($name);
            $ips = array_column($records, 'ip');

            return [
                'name' => $name,
                'ips' => $ips,
                'ttl' => (int) (collect($records)->max('ttl') ?? 0),
                'front' => SiteProbe::front($ips, $old, $new),
                'reaches' => null,
                'answer' => null,
            ];
        });

        $fronted = $rows->whereIn('front', ['cloudflare', 'proxy'])->pluck('name')->all();

        if ($fronted !== []) {
            try {
                $results = app(TrafficCheck::class)->reaching($this->newSite(), $fronted);
            } catch (Throwable $e) {
                $results = array_fill_keys($fronted, ['reaches' => null, 'status' => null, 'error' => Str::limit($e->getMessage(), 200)]);
            }

            $rows = $rows->map(fn (array $row) => isset($results[$row['name']])
                ? [...$row, 'reaches' => $results[$row['name']]['reaches'], 'answer' => TrafficCheck::describe($results[$row['name']])]
                : $row);
        }

        $this->dns = $rows->values()->all();
    }

    /** The application on the new server, to place the test file in. */
    private function newSite(): RemoteApp
    {
        $paths = SitePaths::for((array) $this->migration->snap('site', []), $this->migration->snap('server.php_version'));
        $server = app(ForgeClient::class)->server((int) $this->migration->target_server_id);

        return new RemoteApp(app(Ssh::class)->to($server, $paths->user), $paths);
    }

    // ----- helpers ----------------------------------------------------------

    /** @param  array<string, mixed>  $options */
    private function launch(RunType $type, array $options = []): void
    {
        try {
            app(MigrationRunner::class)->start($this->migration, $type, Auth::id(), $options);
        } catch (DomainException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());
        }

        $this->reset('confirmFinal', 'confirmRollback', 'confirmDiscard');
        $this->runId = null;
        $this->reload();
    }

    private function continueRun(bool $acknowledge): void
    {
        $run = $this->migration->runs()->whereIn('status', [RunStatus::Failed, RunStatus::Waiting])->first();

        try {
            if ($run) {
                app(MigrationRunner::class)->resume($run, $acknowledge);
            }
        } catch (DomainException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());
        }

        $this->runId = null;
        $this->reload();
    }

    /** The domain must be typed out before anything that causes downtime or deletes things. */
    private function confirmed(string $field): bool
    {
        $this->resetErrorBag($field);

        if (trim($this->{$field}) === $this->migration->domain) {
            return true;
        }

        $this->addError($field, "Type {$this->migration->domain} to confirm.");

        return false;
    }

    private function syncForm(): void
    {
        if ($this->databaseName === '') {
            $this->databaseName = (string) $this->migration->option('database.name', '');
        }

        if ($this->databaseUser === '') {
            $this->databaseUser = (string) $this->migration->option('database.user', '');
        }
    }

    /** Forget everything computed for this request: an action has just changed it. */
    private function reload(): void
    {
        $this->migration->refresh();

        unset(
            $this->preflight, $this->rehearsalBlockers, $this->run, $this->history, $this->available,
            $this->busy, $this->copied, $this->envChanges, $this->hasTargetResources, $this->trialCopySeconds,
        );
    }
}; ?>

@php
    $status = $migration->status;
    $run = $this->run;
    $busy = $this->busy;
    $available = $this->available;
    $targetIp = $migration->option('target_ip');
    $sourceIp = $migration->option('source_ip');
@endphp

<section class="mx-auto w-full max-w-5xl space-y-6">
    {{-- Fast refresh while something is working, slow otherwise (another person, or the watcher, may change things). --}}
    @if ($busy)
        <div wire:poll.2s wire:key="poll-fast"></div>
    @else
        <div wire:poll.15s wire:key="poll-slow"></div>
    @endif

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1">{{ $migration->domain }}</flux:heading>
                <flux:badge :color="$status->color()">{{ $status->label() }}</flux:badge>
            </div>
            <flux:subheading size="lg">
                {{ $migration->source_server_name }} → {{ $migration->target_server_name }}
            </flux:subheading>
        </div>

        <flux:button variant="ghost" icon="arrow-left" :href="route('dashboard')" wire:navigate>All migrations</flux:button>
    </div>

    @if ($migration->source_alert)
        <flux:callout variant="danger" icon="exclamation-triangle">
            <flux:callout.heading>The old site may be serving visitors again</flux:callout.heading>
            <flux:callout.text>
                {{ $migration->source_alert }}
                Two copies of the site running at once will each change their own database. Put the old site back into maintenance mode in Forge, or roll back.
                @if ($migration->source_checked_at)
                    Checked {{ $migration->source_checked_at->diffForHumans() }}.
                @endif
            </flux:callout.text>
        </flux:callout>
    @endif

    @include('partials.migration.status')

    @if ($status === MigrationStatus::Draft)
        @include('partials.migration.review')
    @endif

    @if ($run)
        @include('partials.migration.run')
    @endif

    @include('partials.migration.actions')

    @if ($this->history->count() > 1)
        <div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
            <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                <flux:heading size="lg">History</flux:heading>
            </div>

            <ul class="divide-y divide-zinc-100 dark:divide-zinc-700/60">
                @foreach ($this->history as $past)
                    <li class="flex flex-wrap items-center gap-3 px-5 py-3 text-sm" wire:key="history-{{ $past->id }}">
                        <span class="font-medium">{{ $past->type->label() }}</span>
                        <flux:badge size="sm" :color="$past->status->color()">{{ $past->status->value }}</flux:badge>
                        <span class="text-zinc-500 dark:text-zinc-400">
                            {{ $past->created_at->format('j M Y H:i') }}{{ $past->user ? ' · '.$past->user->name : '' }}
                        </span>
                        <span class="flex-1"></span>
                        @if ($run && $past->id === $run->id)
                            <span class="text-zinc-400">shown above</span>
                        @else
                            <flux:button size="xs" variant="ghost" wire:click="showRun({{ $past->id }})">Show steps</flux:button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>

@php
    $preflight = $this->preflight;
    $copied = $this->copied;
    $levels = [
        'block' => ['x-circle', 'text-red-500'],
        'warn' => ['exclamation-triangle', 'text-amber-500'],
        'info' => ['information-circle', 'text-sky-500'],
        'ok' => ['check-circle', 'text-green-500'],
    ];
@endphp

{{-- Checks --}}
<div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
        <div>
            <flux:heading size="lg">Checks</flux:heading>
            @if ($preflight['status'] === 'ready')
                <flux:text>
                    {{ $preflight['blocks'] }} {{ str('problem')->plural($preflight['blocks']) }} to fix,
                    {{ $preflight['warnings'] }} {{ str('warning')->plural($preflight['warnings']) }} to read.
                </flux:text>
            @endif
        </div>

        @if ($preflight['status'] !== 'reading')
            <flux:button size="sm" icon="arrow-path" wire:click="recheck" :disabled="$preflight['working']">Check again</flux:button>
        @endif
    </div>

    <div class="space-y-4 px-5 py-4">
        @if ($preflight['status'] === 'reading')
            <div class="flex items-center gap-3 text-sm">
                <flux:icon.loading class="size-5" />
                {{ $preflight['servers'] === 'running' ? 'Reading the site from Forge, then installing the SSH key and checking both servers…' : 'Reading the site from Forge…' }}
            </div>
        @elseif ($preflight['status'] === 'failed')
            <flux:callout variant="danger" icon="x-circle">
                <flux:callout.heading>The site could not be read from Forge</flux:callout.heading>
                <flux:callout.text>{{ $preflight['error'] }}</flux:callout.text>
            </flux:callout>
        @endif

        @if ($preflight['slow'])
            <flux:callout variant="warning" icon="clock">
                <flux:callout.text>
                    This is taking longer than usual. Checks run on the tool's queue worker; if it is not running nothing will happen.
                    <flux:callout.link :href="route('system')" wire:navigate>See the System page</flux:callout.link>
                </flux:callout.text>
            </flux:callout>
        @endif

        @if ($preflight['checks'] !== [])
            <ul class="divide-y divide-zinc-100 dark:divide-zinc-700/60">
                @foreach ($preflight['checks'] as $check)
                    <li class="flex gap-3 py-2.5" wire:key="check-{{ $check['key'] }}-{{ $loop->index }}">
                        <flux:icon :name="$levels[$check['level']][0] ?? 'information-circle'" variant="mini" class="mt-0.5 shrink-0 {{ $levels[$check['level']][1] ?? 'text-zinc-400' }}" />
                        <div class="min-w-0">
                            <div class="text-sm font-medium text-zinc-800 dark:text-white">{{ $check['title'] }}</div>
                            @if ($check['detail'] !== '')
                                <div class="mt-0.5 whitespace-pre-line break-words text-sm text-zinc-500 dark:text-zinc-400">{{ $check['detail'] }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($preflight['status'] === 'ready')
            @if ($preflight['servers'] === 'running')
                <div class="flex items-center gap-3 text-sm">
                    <flux:icon.loading class="size-5" />
                    Installing the SSH key and checking both servers…
                </div>
            @elseif ($preflight['servers'] === 'done')
                <div class="flex flex-wrap items-center gap-3">
                    <flux:text>Both servers were checked over SSH.</flux:text>
                    <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="runServerChecks">Run the server checks again</flux:button>
                </div>
            @else
                @if ($preflight['servers'] === 'failed')
                    <flux:callout variant="danger" icon="x-circle">
                        <flux:callout.heading>The server checks did not finish</flux:callout.heading>
                        <flux:callout.text>{{ $preflight['servers_error'] }}</flux:callout.text>
                    </flux:callout>
                @endif

                <flux:callout icon="key">
                    <flux:callout.heading>Server checks have not been run</flux:callout.heading>
                    <flux:callout.text>
                        They compare the two servers (PHP extensions, MySQL, Node, Redis, disk space), make a test dump of the database without its data,
                        and list files on the old server that are not in git.
                        To log in, the tool first adds its own SSH key to both servers through Forge, for the forge user and for the site's own user if it is isolated.
                        Nothing else is changed.
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button variant="primary" wire:click="runServerChecks">Install the key and run the server checks</flux:button>
                    </x-slot>
                </flux:callout>
            @endif
        @endif
    </div>
</div>

@if ($copied)
    {{-- What is copied --}}
    <div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
        <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
            <flux:heading size="lg">What will be copied</flux:heading>
        </div>

        <div class="grid gap-x-10 gap-y-6 px-5 py-4 md:grid-cols-2">
            @foreach (['rehearsal' => 'During the rehearsal', 'final' => 'Only at the final cutover'] as $part => $title)
                <div>
                    <flux:heading>{{ $title }}</flux:heading>
                    <dl class="mt-2 space-y-2 text-sm">
                        @foreach ($copied[$part] as $item)
                            <div>
                                <dt class="font-medium text-zinc-800 dark:text-white">{{ $item['label'] }}</dt>
                                <dd class="break-words text-zinc-500 dark:text-zinc-400">{{ $item['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    @if ($part === 'final')
                        <flux:text class="mt-3">
                            These stay off until the final cutover: the rehearsed site holds real data and the real .env,
                            so its scheduler or queue workers would send real emails and call real services a second time.
                        </flux:text>
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    {{-- Database --}}
    <div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
        <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
            <flux:heading size="lg">Database on the new server</flux:heading>
            <flux:text>A new database and a user for it are created, with a new password. The .env on the new site is changed to match and nothing else in it is touched.</flux:text>
        </div>

        <div class="space-y-5 px-5 py-4">
            <form wire:submit="saveDatabase" class="grid items-end gap-4 md:grid-cols-[1fr_1fr_auto]">
                <flux:input wire:model="databaseName" label="Database name" />
                <flux:input wire:model="databaseUser" label="Database user" />
                <flux:button type="submit">Save and check again</flux:button>
            </form>

            <div>
                <flux:heading>Changes to the .env</flux:heading>
                <table class="mt-2 w-full text-sm">
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-700/60">
                        @foreach ($this->envChanges as $change)
                            <tr>
                                <td class="py-1.5 pe-4 font-mono text-xs text-zinc-800 dark:text-white">{{ $change['key'] }}</td>
                                <td class="py-1.5 pe-4 break-all text-zinc-500 line-through dark:text-zinc-400">{{ $change['from'] === '' ? '(empty)' : $change['from'] }}</td>
                                <td class="py-1.5 break-all text-zinc-800 dark:text-white">{{ $change['to'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Files that are not in git --}}
    @if ($preflight['untracked_files'] !== [])
        <div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
            <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                <flux:heading size="lg">Files on the old server that are not in git</flux:heading>
                <flux:text>A fresh clone on the new server will not have these. Tick the ones the site needs (for example Passport keys or a service-account file); leave uploads and caches.</flux:text>
            </div>

            <div class="max-h-80 overflow-y-auto px-5 py-4">
                <flux:checkbox.group wire:model="copyFiles">
                    @foreach ($preflight['untracked_files'] as $file)
                        <flux:checkbox :value="$file" :label="$file" wire:key="file-{{ md5($file) }}" />
                    @endforeach
                </flux:checkbox.group>
            </div>
        </div>
    @endif

    {{-- By hand --}}
    <div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
        <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
            <flux:heading size="lg">Not copied: to do by hand</flux:heading>
            <flux:text>Forge does not make these available, so the tool cannot move them. The list is shown again after cutover.</flux:text>
        </div>

        <ul class="list-disc space-y-1.5 px-5 py-4 ps-10 text-sm text-zinc-600 dark:text-zinc-300">
            @foreach ($this->manualItems as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
    </div>
@endif

{{-- Start --}}
<div class="rounded-xl border border-zinc-200 px-5 py-4 dark:border-zinc-700">
    <flux:heading size="lg">Start the rehearsal</flux:heading>
    <flux:text class="mt-1">
        Creates the database and the site on {{ $migration->target_server_name }}, deploys it and imports a trial copy of the data.
        The old site stays live and is only read. Nothing that does background work is switched on.
    </flux:text>

    @if ($this->rehearsalBlockers !== [])
        <ul class="mt-3 list-disc space-y-1 ps-5 text-sm text-amber-700 dark:text-amber-400">
            @foreach ($this->rehearsalBlockers as $blocker)
                <li>{{ $blocker }}</li>
            @endforeach
        </ul>
    @endif

    <div class="mt-4 flex flex-wrap items-center gap-3">
        <flux:button variant="primary" icon="play" wire:click="startRehearsal" :disabled="$this->rehearsalBlockers !== [] || ! $available['rehearsal']">Start rehearsal</flux:button>
        <flux:button variant="ghost" icon="trash" wire:click="discard" wire:confirm="Discard this migration? Nothing has been created on the new server.">Discard</flux:button>
    </div>
</div>

@php
    use App\Enums\MigrationStatus;
    use App\Migration\SiteProbe;

    $goLive = (bool) $migration->stateGet('golive.started');
    $certificateWarnings = (array) $migration->stateGet('warnings.certificates', []);
    $jobsLeft = (int) $migration->stateGet('window.left_behind.ready', 0) + (int) $migration->stateGet('window.left_behind.delayed', 0);
    $rollbackDump = $migration->stateGet('rollback.dump');
    $trial = $this->trialCopySeconds;
    $card = 'rounded-xl border border-zinc-200 px-5 py-4 dark:border-zinc-700';
@endphp

{{-- ===== Rehearsed: look at it, then cut over ===== --}}
@if ($status === MigrationStatus::Rehearsed)
    <div class="{{ $card }}">
        <flux:heading size="lg">Look at the new site before DNS moves</flux:heading>
        <flux:text class="mt-1">
            Add this line to the hosts file on your own computer and open the site in a browser. Remove the line afterwards.
        </flux:text>

        @if ($targetIp)
            <pre class="mt-3 overflow-x-auto rounded-lg bg-zinc-50 p-3 text-sm text-zinc-800 dark:bg-zinc-900 dark:text-zinc-200">{{ $targetIp }} {{ implode(' ', $this->names) }}</pre>
        @endif

        <flux:text class="mt-3">
            The new site uses the real .env, so anything a page request triggers there (an email, a payment call) is real.
            What you change in its database is thrown away at the final cutover.
        </flux:text>

        @if ($certificateWarnings !== [])
            <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4">
                <flux:callout.heading>HTTPS will not work on the new server for {{ implode(', ', $certificateWarnings) }}</flux:callout.heading>
                <flux:callout.text>
                    The certificate could not be cloned from the old site (see the "Clone" step of the rehearsal).
                    Install a certificate for {{ count($certificateWarnings) === 1 ? 'that name' : 'those names' }} on the new site in Forge before cutover,
                    or accept that HTTPS fails after the DNS switch until one is issued.
                </flux:callout.text>
            </flux:callout>
        @endif
    </div>

    <div class="{{ $card }}">
        <flux:heading size="lg">Final cutover</flux:heading>

        <ol class="mt-2 list-decimal space-y-1 ps-5 text-sm text-zinc-600 dark:text-zinc-300">
            <li>The new site is redeployed with the latest code, .env and deployment script. The old site is still live.</li>
            <li><strong>Downtime starts:</strong> the old site goes into maintenance mode, its queues are drained and its workers and cron entries stopped.</li>
            <li>A fresh copy of the database is imported on the new server and compared with the old one, table by table.</li>
            <li>The new site is brought up and tested, then its scheduler, Horizon, workers and push-to-deploy are switched on.</li>
            <li><strong>You switch DNS</strong> to {{ $targetIp ?: 'the new server' }} (behind Cloudflare or another proxy, you change the address there). Visitors see the old server's maintenance page until it takes effect.</li>
        </ol>

        <flux:text class="mt-3">
            @if ($trial !== null)
                The trial copy of the database took {{ $trial >= 90 ? round($trial / 60).' minutes' : $trial.' seconds' }}; expect the downtime before DNS to be that plus a few minutes.
            @endif
            You can abort and bring the old site back up at any point before the new site starts going live.
        </flux:text>

        <div class="mt-4 space-y-4">
            <flux:checkbox wire:model="skipDrain" label="Do not wait for queued jobs to finish on the old site" description="Jobs still waiting in its queues are left behind. Leave this off unless the queues are known to be empty or disposable." />

            <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,20rem)_auto] sm:justify-start">
                <flux:input wire:model="confirmFinal" label="Type {{ $migration->domain }} to confirm" autocomplete="off" />
                <flux:button variant="danger" wire:click="startFinal" :disabled="! $available['final']">Start the final cutover</flux:button>
            </div>
        </div>
    </div>
@endif

{{-- ===== Final cutover stopped part-way ===== --}}
@if ($status === MigrationStatus::Finalizing && ! $busy)
    @if ($available['abort'])
        <div class="{{ $card }}">
            <flux:heading size="lg">Abort the cutover</flux:heading>
            <flux:text class="mt-1">
                Brings the old site back up and puts back everything the cutover changed on it: maintenance mode, push-to-deploy, its workers and its cron entries.
                The new site returns to its rehearsed state. You can start the final cutover again later.
            </flux:text>

            <div class="mt-4">
                <flux:button variant="danger" icon="arrow-uturn-left" wire:click="abort" wire:confirm="Abort the cutover and bring the old site back up?">Abort and bring the old site back up</flux:button>
            </div>
        </div>
    @endif
@endif

{{-- ===== Cut over: DNS, certificates, checklist, finish ===== --}}
@if ($status === MigrationStatus::CutOver || $status === MigrationStatus::Completed)
    @php
        // What is known about the way to the site: from the last check, else from the review before the rehearsal.
        $reviewed = collect($migration->preflight['api'] ?? [])->firstWhere('key', 'dns.proxy');
        $front = collect($dns ?? [])->pluck('front')->first(fn ($found) => in_array($found, ['cloudflare', 'proxy'], true))
            ?? ($reviewed ? (str_contains($reviewed['title'] ?? '', 'Cloudflare') ? 'cloudflare' : 'proxy') : null);
        $names = implode(', ', $this->names);
    @endphp

    <div class="{{ $card }}">
        <flux:heading size="lg">{{ $status === MigrationStatus::CutOver ? 'Switch DNS' : 'DNS' }}</flux:heading>
        <flux:text class="mt-1">
            @if ($front === 'cloudflare')
                Cloudflare is in front of this site. In Cloudflare's DNS settings, change the A record of {{ $names }} to <strong>{{ $targetIp ?: 'the new server' }}</strong> and leave it proxied.
                That takes effect within seconds. Public DNS goes on showing Cloudflare's addresses, so the check below asks for a test file through each name to see which server answers.
            @elseif ($front === 'proxy')
                Something sits in front of this site: a proxy, CDN or load balancer. For {{ $names }}, change the server it passes requests on to (its origin) to <strong>{{ $targetIp ?: 'the new server' }}</strong>.
                Public DNS goes on showing the proxy's addresses, so the check below asks for a test file through each name to see which server answers.
            @else
                Point {{ $names }} at <strong>{{ $targetIp ?: 'the new server' }}</strong>.
                If Cloudflare or another proxy sits in front of the site, change the address there instead.
            @endif
        </flux:text>

        <div class="mt-4">
            <flux:button icon="globe-alt" wire:click="checkVisitors" wire:loading.attr="disabled" wire:target="checkVisitors">Check where visitors go</flux:button>
        </div>

        @if ($dns !== null)
            <table class="mt-4 w-full text-sm">
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-700/60">
                    @foreach ($dns as $record)
                        @php
                            // A page left open since before this check existed still holds rows without these.
                            $record += ['front' => SiteProbe::front($record['ips'], $sourceIp, $targetIp), 'reaches' => null, 'answer' => null];
                            $via = $record['front'] === 'cloudflare' ? 'Cloudflare' : 'The proxy';
                            $verdict = match (true) {
                                $record['front'] === 'none' => ['No A record found', 'zinc'],
                                $record['front'] === 'new' => ['Points at the new server', 'green'],
                                $record['front'] === 'old' => ['Still points at the old server', 'amber'],
                                $record['reaches'] === true => ['Visitors reach the new server', 'green'],
                                $record['reaches'] === false => [$via.' does not send visitors to the new server yet', 'amber'],
                                default => ['Could not tell', 'zinc'],
                            };
                            $where = match ($record['front']) {
                                'cloudflare' => 'Cloudflare · ',
                                'proxy' => 'A proxy · ',
                                default => '',
                            };
                        @endphp
                        <tr>
                            <td class="py-2 pe-4 align-top font-medium text-zinc-800 dark:text-white">{{ $record['name'] }}</td>
                            <td class="py-2 pe-4 align-top text-zinc-500 dark:text-zinc-400">
                                {{ $where }}{{ implode(', ', $record['ips']) ?: '—' }}{{ $record['ttl'] && ! $where ? ' · TTL '.$record['ttl'].'s' : '' }}
                                @if ($record['answer'])
                                    <div class="mt-0.5">A request for it {{ $record['answer'] }}.</div>
                                @endif
                            </td>
                            <td class="py-2 align-top"><flux:badge size="sm" :color="$verdict[1]">{{ $verdict[0] }}</flux:badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <flux:text class="mt-2">This is what the tool's own server sees; where a name points straight at a server, other resolvers can lag behind by the old TTL.</flux:text>
        @endif
    </div>

    <div class="{{ $card }}">
        <flux:heading size="lg">Certificates</flux:heading>
        <flux:text class="mt-1">
            The new site answers HTTPS with certificates cloned from the old site. Cloned certificates do not renew.
            Once visitors reach the new server, issue Let's Encrypt certificates that do.
        </flux:text>

        @if ($certificateWarnings !== [])
            <flux:text class="mt-2 text-amber-700 dark:text-amber-400">
                The certificate could not be cloned for {{ implode(', ', $certificateWarnings) }}: HTTPS does not work for {{ count($certificateWarnings) === 1 ? 'that name' : 'those names' }} on the new server until a certificate is issued.
            </flux:text>
        @endif

        <div class="mt-4">
            <flux:button icon="shield-check" wire:click="issueCertificates" :disabled="! $available['certificates']">Issue Let's Encrypt certificates</flux:button>
        </div>
    </div>

    <div class="{{ $card }}">
        <flux:heading size="lg">To do by hand</flux:heading>
        <ul class="mt-2 list-disc space-y-1.5 ps-5 text-sm text-zinc-600 dark:text-zinc-300">
            @foreach ((array) $migration->stateGet('warnings.processes', []) as $command)
                <li>Forge's API would not create this background process on the new site. Create it there by hand: <code class="text-xs">{{ $command }}</code></li>
            @endforeach
            @if ($migration->stateGet('warnings.redis'))
                <li>Redis on the new server was not cleared at cutover. Clear the new site's cache by hand so it does not serve entries left over from the rehearsal.</li>
            @endif
            @if ($jobsLeft > 0)
                <li>{{ $jobsLeft }} queued or delayed {{ str('job')->plural($jobsLeft) }} stayed in the old site's queues and will not run on the new server. Look at them on the old server if they matter.</li>
            @endif
            @foreach ($this->manualItems as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
    </div>
@endif

@if ($status === MigrationStatus::CutOver)
    <div class="{{ $card }}">
        <flux:heading size="lg">Finish</flux:heading>
        <flux:text class="mt-1">
            When DNS has moved and you are happy with the new site, mark the migration complete.
            The old site and its database stay where they are, in maintenance mode; delete them in Forge when you no longer need them.
            Rolling back is no longer offered once the migration is complete.
        </flux:text>

        <div class="mt-4 space-y-4">
            <flux:checkbox wire:model="disarm" label="Also switch off the old site's scheduler and Horizon in Forge" description="Then bringing the old site out of maintenance mode by accident cannot start them on out-of-date data." />
            <flux:button variant="primary" icon="check-circle" wire:click="complete" :disabled="! $available['complete']">Mark complete</flux:button>
        </div>
    </div>
@endif

{{-- ===== Roll back (after the new site has started going live) ===== --}}
@if ($available['rollback'] && ($status === MigrationStatus::CutOver || ($status === MigrationStatus::Finalizing && $goLive)))
    <div class="{{ $card }}">
        <flux:heading size="lg">Roll back to the old server</flux:heading>
        <flux:text class="mt-1">
            Stops the scheduler, Horizon, workers and push-to-deploy on the new site and puts it into maintenance mode,
            saves a dump of its database to a file on the new server, then brings the old site back up with everything restored.
            <strong>The old site comes back with its data as it was when it went down.</strong>
            Anything written on the new site since then is only in the saved dump, for you to reconcile by hand.
            If DNS has already moved, point it back at {{ $sourceIp ?: 'the old server' }} (behind Cloudflare or another proxy, change the address there).
        </flux:text>

        <div class="mt-4 grid items-end gap-3 sm:grid-cols-[minmax(0,20rem)_auto] sm:justify-start">
            <flux:input wire:model="confirmRollback" label="Type {{ $migration->domain }} to confirm" autocomplete="off" />
            <flux:button variant="danger" icon="arrow-uturn-left" wire:click="rollBack">Roll back</flux:button>
        </div>
    </div>
@endif

{{-- ===== Rolled back ===== --}}
@if ($status === MigrationStatus::RolledBack && $rollbackDump)
    <div class="{{ $card }}">
        <flux:heading size="lg">Data written on the new site</flux:heading>
        <flux:text class="mt-1">
            A dump of the new site's database, taken at rollback, is saved on {{ $migration->target_server_name }}:
        </flux:text>
        <pre class="mt-3 overflow-x-auto rounded-lg bg-zinc-50 p-3 text-sm text-zinc-800 dark:bg-zinc-900 dark:text-zinc-200">{{ $rollbackDump }}</pre>
        <flux:text class="mt-3">Rehearsing again, or discarding, replaces or deletes the new site's database but leaves this file.</flux:text>
    </div>
@endif

{{-- ===== Rehearse again / discard ===== --}}
@if ($status !== MigrationStatus::Draft && ! $busy && ($available['rehearsal'] || $available['discard']))
    <div class="{{ $card }}">
        <flux:heading size="lg">Other options</flux:heading>

        <div class="mt-3 divide-y divide-zinc-100 dark:divide-zinc-700/60">
            @if ($available['rehearsal'])
                <div class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <flux:text class="max-w-xl">
                        <strong class="text-zinc-800 dark:text-white">Run the rehearsal again from the start.</strong>
                        Re-reads the old site, re-applies its settings to the new site, redeploys it and replaces the trial copy of the database. No downtime.
                    </flux:text>
                    <flux:button icon="arrow-path" wire:click="startRehearsal" wire:confirm="Run the rehearsal again? The trial copy of the database on the new server is replaced.">Rehearse again</flux:button>
                </div>
            @endif

            @if ($available['discard'])
                <div class="py-3">
                    <flux:text class="max-w-xl">
                        <strong class="text-zinc-800 dark:text-white">Discard this migration.</strong>
                        Deletes the site, the database and the database user this migration created on {{ $migration->target_server_name }}, and nothing else.
                        The old site is not touched.
                    </flux:text>

                    <div class="mt-3 grid items-end gap-3 sm:grid-cols-[minmax(0,20rem)_auto] sm:justify-start">
                        @if ($this->hasTargetResources)
                            <flux:input wire:model="confirmDiscard" label="Type {{ $migration->domain }} to confirm" autocomplete="off" />
                        @endif
                        <flux:button variant="danger" icon="trash" wire:click="discard">Discard</flux:button>
                    </div>
                </div>
            @endif
        </div>
    </div>
@endif

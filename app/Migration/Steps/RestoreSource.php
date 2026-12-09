<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;
use Throwable;

/**
 * Puts back everything the downtime window changed on the old site, from
 * the record made as each change happened, and brings it up.
 */
class RestoreSource extends Step
{
    public function label(): string
    {
        return 'Restore the old site and bring it back up';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->state('window') ? null : 'the old site was never taken down.';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->sourceServerId();
        $site = $c->sourceSiteId();

        $this->recreateCronEntries($c, $server, $site);
        $this->startProcesses($c, $server);

        if ($c->state('window.push_to_deploy')) {
            ForgeOps::setPushToDeploy($c, $server, $site, true);
            $c->log('Push-to-deploy turned back on.');
        }

        $this->bringUp($c, $server, $site);

        $status = $c->probe->status((string) ($c->sourceServer()['ip_address'] ?? ''), $c->domain(), '/', $c->sourceUsesHttps());

        if ($status === null || $status === 503) {
            throw new RuntimeException('The old site still answers '.($status ?? 'nothing').' after being brought up. Check it in Forge.');
        }

        $c->log("The old site is up: a request to the old server answered {$status}.");

        // Only once everything is confirmed back.
        $c->forget('window');
        $c->migration->update(['source_alert' => null]);
    }

    private function recreateCronEntries(MigrationContext $c, int $server, int $site): void
    {
        $removed = (array) $c->state('window.removed_jobs', []);

        if ($removed === []) {
            return;
        }

        $present = collect($c->forge->siteScheduledJobs($server, $site));

        foreach ($removed as $job) {
            if ($present->contains(fn (array $current) => $current['command'] === $job['command'] && $current['user'] === $job['user'])) {
                continue;
            }

            $c->forge->createSiteScheduledJob($server, $site, $job);
            $c->log("Cron entry recreated: {$job['command']}");
        }
    }

    private function startProcesses(MigrationContext $c, int $server): void
    {
        foreach ((array) $c->state('window.stopped_processes', []) as $id) {
            try {
                $c->forge->backgroundProcessAction($server, (int) $id, 'start');
                $c->log("Process {$id} started.");
            } catch (Throwable $e) {
                $c->log("Could not start process {$id}: {$e->getMessage()}. Start it in Forge.");
            }
        }
    }

    private function bringUp(MigrationContext $c, int $server, int $site): void
    {
        try {
            ForgeOps::setMaintenance($c, $server, $site, false);
            $c->log('Forge reports the old site out of maintenance mode.');
        } catch (Throwable $e) {
            // The old site must come back even if Forge's API cannot be reached.
            $c->log('Forge could not take the old site out of maintenance mode ('.$e->getMessage().'); using `artisan up` over SSH instead.');
        }

        $c->sourceApp()->tryArtisan('up');
    }
}

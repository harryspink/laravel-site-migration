<?php

namespace App\Migration;

/**
 * "Dormant" means the new site can serve pages but does no work of its own:
 * no scheduler, no Horizon, no Pulse, no cron entries, no worker processes,
 * no deploys on push. A dormant copy of production cannot send a second
 * set of emails or charge anyone twice.
 */
class Dormancy
{
    /** Integrations that process work, as opposed to serving requests. */
    public const PROCESSING = ['scheduler' => 'laravel-scheduler', 'horizon' => 'horizon', 'pulse' => 'pulse'];

    /** Integrations that only serve requests, and so run during rehearsal. */
    public const SERVING = ['octane' => 'octane', 'reverb' => 'reverb', 'inertia' => 'inertia'];

    /**
     * Everything currently switched on that should not be.
     *
     * @return array<int, array{type: string, label: string, name?: string, id?: int}>
     */
    public static function active(MigrationContext $c): array
    {
        if (! $c->hasTargetSite()) {
            return [];
        }

        $server = $c->targetServerId();
        $site = $c->targetSiteId();
        $active = [];

        foreach (self::PROCESSING as $key => $name) {
            if ($c->forge->integration($server, $site, $name)['enabled']) {
                $active[] = ['type' => 'integration', 'name' => $name, 'label' => $key.' is enabled'];
            }
        }

        $serving = [];
        foreach (self::SERVING as $name) {
            $serving[] = $c->forge->integration($server, $site, $name)['process_id'];
        }

        foreach ($c->forge->backgroundProcesses($server, $site) as $process) {
            if (! in_array($process['id'], array_filter($serving), true)) {
                $active[] = ['type' => 'process', 'id' => $process['id'], 'label' => 'process "'.$process['command'].'"'];
            }
        }

        foreach ($c->forge->siteScheduledJobs($server, $site) as $job) {
            $active[] = ['type' => 'job', 'id' => $job['id'], 'label' => 'cron entry "'.$job['command'].'"'];
        }

        if ($c->targetSite()['quick_deploy'] ?? false) {
            $active[] = ['type' => 'push-to-deploy', 'label' => 'push-to-deploy is on'];
        }

        return $active;
    }
}

<?php

namespace App\Migration;

use App\Forge\ForgeException;

/** Forge operations several steps share: each one makes a change and waits until Forge has applied it. */
class ForgeOps
{
    /** @param  array<string, mixed>  $data */
    public static function setIntegration(MigrationContext $c, int $server, int $site, string $name, bool $on, array $data = []): void
    {
        if ($c->forge->integration($server, $site, $name)['enabled'] === $on) {
            return;
        }

        $on
            ? $c->forge->enableIntegration($server, $site, $name, $data)
            : $c->forge->disableIntegration($server, $site, $name);

        $c->wait(
            fn () => $c->forge->integration($server, $site, $name)['enabled'] === $on ?: null,
            'resource',
            $name.' to be '.($on ? 'enabled' : 'disabled'),
        );
    }

    public static function setMaintenance(MigrationContext $c, int $server, int $site, bool $on): void
    {
        self::setIntegration($c, $server, $site, 'laravel-maintenance', $on, ['status' => 503]);
    }

    public static function setPushToDeploy(MigrationContext $c, int $server, int $site, bool $on): void
    {
        if ((bool) ($c->forge->site($site)['quick_deploy'] ?? false) === $on) {
            return;
        }

        $on ? $c->forge->enablePushToDeploy($server, $site) : $c->forge->disablePushToDeploy($server, $site);

        $c->wait(
            fn () => (bool) ($c->forge->site($site)['quick_deploy'] ?? false) === $on ?: null,
            'resource',
            'push-to-deploy to be turned '.($on ? 'on' : 'off'),
        );
    }

    public static function deleteProcess(MigrationContext $c, int $server, int $process): void
    {
        try {
            $c->forge->deleteBackgroundProcess($server, $process);
        } catch (ForgeException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }
        }

        $c->forge->waitUntilGone(
            fn () => $c->forge->backgroundProcess($server, $process),
            (int) config('migrator.timeouts.resource'),
            'the background process',
        );
    }

    public static function deleteSiteJob(MigrationContext $c, int $server, int $site, int $job): void
    {
        try {
            $c->forge->deleteSiteScheduledJob($server, $site, $job);
        } catch (ForgeException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }
        }

        $c->wait(
            fn () => collect($c->forge->siteScheduledJobs($server, $site))->doesntContain('id', $job) ?: null,
            'resource',
            'the cron entry to be removed',
        );
    }

    /**
     * Switch off everything on the new site that does work of its own, then
     * confirm from Forge's actual state (not from our records) that it is off.
     */
    public static function makeTargetDormant(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        foreach (Dormancy::active($c) as $item) {
            $c->log('Switching off: '.$item['label']);

            match ($item['type']) {
                'integration' => self::setIntegration($c, $server, $site, $item['name'], false),
                'process' => self::deleteProcess($c, $server, $item['id']),
                'job' => self::deleteSiteJob($c, $server, $site, $item['id']),
                'push-to-deploy' => self::setPushToDeploy($c, $server, $site, false),
            };
        }

        $remaining = Dormancy::active($c);

        if ($remaining !== []) {
            throw new \RuntimeException('Could not make the new site dormant: '.implode(', ', array_column($remaining, 'label')).'.');
        }
    }
}

<?php

namespace App\Migration\Guards;

use App\Forge\ForgeClient;
use App\Migration\GuardFailed;
use App\Migration\MigrationContext;
use App\Migration\SiteProbe;
use App\Models\SiteMigration;

/**
 * Checked two ways: Forge reports maintenance mode enabled, and an
 * ordinary page requested from the old server returns 503. (The health
 * route is no use here: Laravel keeps it answering 200 while down.)
 */
class SourceIsDown implements Guard
{
    public function check(MigrationContext $c): void
    {
        $problem = self::problem($c);

        if ($problem) {
            throw new GuardFailed($problem.' Nothing further will be done until the old site is confirmed down.');
        }
    }

    /** Null when the source is confirmed down, otherwise what is wrong. */
    public static function problem(MigrationContext $c): ?string
    {
        return self::problemFor($c->forge, $c->probe, $c->migration);
    }

    public static function problemFor(ForgeClient $forge, SiteProbe $probe, SiteMigration $migration): ?string
    {
        $maintenance = $forge->integration((int) $migration->source_server_id, (int) $migration->source_site_id, 'laravel-maintenance');

        if (! $maintenance['enabled']) {
            return 'Forge reports that the old site is no longer in maintenance mode.';
        }

        $ip = (string) $migration->snap('server.ip_address', '');
        $status = $probe->status($ip, (string) $migration->domain, '/', (bool) $migration->snap('site.https', false));

        if ($status !== 503) {
            return 'The old site answered a normal request with '.($status ?? 'no response').' instead of 503.';
        }

        return null;
    }
}

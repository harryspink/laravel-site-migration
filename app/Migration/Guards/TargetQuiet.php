<?php

namespace App\Migration\Guards;

use App\Migration\GuardFailed;
use App\Migration\MigrationContext;

/** The new site must not be serving requests while its database is replaced. */
class TargetQuiet implements Guard
{
    public function check(MigrationContext $c): void
    {
        if (! $c->hasTargetSite()) {
            return;
        }

        // Not installed yet: there is no application to serve anything.
        if (! $c->targetApp()->exists()) {
            return;
        }

        $maintenance = $c->forge->integration($c->targetServerId(), $c->targetSiteId(), 'laravel-maintenance');

        if (! $maintenance['enabled']) {
            throw new GuardFailed('The new site is not in maintenance mode, so its database cannot be replaced safely.');
        }
    }
}

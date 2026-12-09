<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;

/** Takes the new site out of maintenance mode so it can be browsed. It stays dormant. */
class ReopenTarget extends Step
{
    public function label(): string
    {
        return 'Take the new site out of maintenance mode';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        if (! $c->hasTargetSite()) {
            return 'the site does not exist on the new server yet.';
        }

        return $c->targetApp()->exists() ? null : 'nothing is deployed on the new site yet.';
    }

    public function handle(MigrationContext $c): void
    {
        ForgeOps::setMaintenance($c, $c->targetServerId(), $c->targetSiteId(), false);

        // With the "cache" maintenance driver on a database store, the old site's
        // "down" flag travels inside the dump. `up` clears it wherever it lives.
        $c->targetApp()->tryArtisan('up');

        if ($c->targetApp()->health()['down']) {
            throw new RuntimeException('The new site still reports maintenance mode after `artisan up`.');
        }

        $c->log('The new site is out of maintenance mode.');
    }
}

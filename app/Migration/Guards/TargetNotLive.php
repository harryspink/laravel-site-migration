<?php

namespace App\Migration\Guards;

use App\Migration\GuardFailed;
use App\Migration\MigrationContext;

/** Once the new site has taken over, its database holds real data and must never be replaced. */
class TargetNotLive implements Guard
{
    public function check(MigrationContext $c): void
    {
        if ($c->migration->status->isLive() || $c->state('golive.started')) {
            throw new GuardFailed('The new site has already gone live. Its database must not be replaced; roll back first if you need to start over.');
        }
    }
}

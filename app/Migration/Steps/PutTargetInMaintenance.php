<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\MigrationContext;
use App\Migration\Step;

class PutTargetInMaintenance extends Step
{
    public function label(): string
    {
        return 'Put the new site into maintenance mode';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->targetApp()->exists() ? null : 'nothing is deployed on the new site yet, so it cannot serve requests.';
    }

    public function handle(MigrationContext $c): void
    {
        ForgeOps::setMaintenance($c, $c->targetServerId(), $c->targetSiteId(), true);
        $c->log('The new site is in maintenance mode.');
    }
}

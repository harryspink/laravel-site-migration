<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\Guards\TargetNotLive;
use App\Migration\MigrationContext;
use App\Migration\Step;

class MakeTargetDormant extends Step
{
    public function label(): string
    {
        return 'Confirm the new site is dormant (no scheduler, Horizon, processes or push-to-deploy)';
    }

    public function guards(): array
    {
        return [TargetNotLive::class];
    }

    public function handle(MigrationContext $c): void
    {
        ForgeOps::makeTargetDormant($c);
        $c->log('Nothing on the new site processes work.');
    }
}

<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\Step;

class EnableTargetScheduler extends Step
{
    public function label(): string
    {
        return 'Go live: enable the Laravel scheduler on the new site';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->snap('integrations.scheduler.enabled') ? null : 'the old site does not use the Laravel scheduler.';
    }

    public function handle(MigrationContext $c): void
    {
        ForgeOps::setIntegration($c, $c->targetServerId(), $c->targetSiteId(), 'laravel-scheduler', true);
        $c->log('Scheduler enabled.');
    }
}

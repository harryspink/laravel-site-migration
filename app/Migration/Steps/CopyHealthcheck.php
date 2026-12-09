<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;

/** Left until now because Forge pings the public URL, which pointed at the old server before. */
class CopyHealthcheck extends Step
{
    public function label(): string
    {
        return 'Set up the health check on the new site';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return filled($c->snap('healthcheck')) ? null : 'the old site has no health check.';
    }

    public function handle(MigrationContext $c): void
    {
        $c->forge->updateHealthcheck($c->targetServerId(), $c->targetSiteId(), (string) $c->snap('healthcheck'));
        $c->log('Health check set to '.$c->snap('healthcheck').'.');
    }
}

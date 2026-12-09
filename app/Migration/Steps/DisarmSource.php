<?php

namespace App\Migration\Steps;

use App\Migration\Dormancy;
use App\Migration\ForgeOps;
use App\Migration\MigrationContext;
use App\Migration\Step;

/**
 * The old site is still installed, held back only by maintenance mode. One
 * stray `artisan up` — a deploy script, a colleague — would restart its
 * scheduler and Horizon on stale data. Turning those off removes the risk.
 */
class DisarmSource extends Step
{
    public function label(): string
    {
        return 'Turn off the scheduler, Horizon and Pulse on the old site';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->run->option('disarm') ? null : 'not requested.';
    }

    public function handle(MigrationContext $c): void
    {
        foreach (Dormancy::PROCESSING as $key => $name) {
            if ($c->forge->integration($c->sourceServerId(), $c->sourceSiteId(), $name)['enabled']) {
                ForgeOps::setIntegration($c, $c->sourceServerId(), $c->sourceSiteId(), $name, false);
                $c->log(ucfirst($key).' turned off on the old site.');
            }
        }

        $c->log('The old site, its database and its files are untouched. Delete them in Forge when you no longer need a way back.');
    }
}

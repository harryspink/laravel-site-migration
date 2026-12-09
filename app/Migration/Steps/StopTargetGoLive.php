<?php

namespace App\Migration\Steps;

use App\Forge\ForgeException;
use App\Migration\ForgeOps;
use App\Migration\MigrationContext;
use App\Migration\Step;

/**
 * Undoes go-live. Works from what is actually switched on at Forge rather
 * than from a list of what go-live did, so nothing can be missed.
 */
class StopTargetGoLive extends Step
{
    public function label(): string
    {
        return 'Stop everything that went live on the new site';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        ForgeOps::makeTargetDormant($c);

        foreach (['webhooks' => 'deployment webhook', 'heartbeats' => 'heartbeat'] as $resource => $label) {
            foreach ($c->forge->siteList($server, $site, $resource) as $item) {
                try {
                    $c->forge->siteDelete($server, $site, $resource, $item['id']);
                    $c->log("Removed {$label}.");
                } catch (ForgeException $e) {
                    $c->log("Could not remove {$label}: ".$e->getMessage());
                }
            }
        }

        $c->forget('golive');
        $c->log('The new site is dormant again.');
    }
}

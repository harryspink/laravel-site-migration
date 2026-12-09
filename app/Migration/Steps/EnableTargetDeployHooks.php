<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\Step;

class EnableTargetDeployHooks extends Step
{
    public function label(): string
    {
        return 'Go live: push-to-deploy, deployment webhooks and heartbeats';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        // What the old site had before cutover turned it off there.
        if ($c->state('window.push_to_deploy') ?? $c->snap('site.quick_deploy')) {
            ForgeOps::setPushToDeploy($c, $server, $site, true);
            $c->log('Push-to-deploy turned on.');
        }

        $existing = collect($c->forge->siteList($server, $site, 'webhooks'))->pluck('url')->all();
        foreach ($c->snap('webhooks', []) as $webhook) {
            if (! in_array($webhook['url'], $existing, true)) {
                $c->forge->siteCreate($server, $site, 'webhooks', ['url' => $webhook['url']]);
                $c->log('Deployment webhook copied.');
            }
        }

        $existing = collect($c->forge->siteList($server, $site, 'heartbeats'))->pluck('name')->all();
        foreach ($c->snap('heartbeats', []) as $heartbeat) {
            if (! in_array($heartbeat['name'], $existing, true)) {
                $c->forge->siteCreate($server, $site, 'heartbeats', array_filter([
                    'name' => $heartbeat['name'],
                    'grace_period' => $heartbeat['grace_period'],
                    'frequency' => $heartbeat['frequency'],
                    'custom_frequency' => $heartbeat['custom_frequency'] ?? null,
                ], fn ($value) => $value !== null));
                $c->log("Heartbeat \"{$heartbeat['name']}\" created. It has a new ping URL: update whatever pings it.");
            }
        }
    }
}

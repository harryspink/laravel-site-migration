<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;
use Illuminate\Support\Str;
use RuntimeException;

class DeployTarget extends Step
{
    private const IN_PROGRESS = ['deploying', 'queued', 'pending'];

    public function label(): string
    {
        return 'Deploy the new site';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        // Forge may already be deploying (it installs and builds a new site by itself).
        $c->wait(
            fn () => in_array($c->forge->deploymentStatus($server, $site)['status'] ?? null, self::IN_PROGRESS, true) ? null : true,
            'deployment',
            'the deployment already in progress to finish',
        );

        $before = $c->forge->deployments($server, $site, 1)[0]['id'] ?? null;

        $deployment = $c->forge->deploy($server, $site);
        $id = $deployment['id'] ?? $c->wait(function () use ($c, $server, $site, $before) {
            $latest = $c->forge->deployments($server, $site, 1)[0]['id'] ?? null;

            return $latest && $latest !== $before ? $latest : null;
        }, 'resource', 'the deployment to start');

        $c->log("Deployment {$id} started.");

        $finished = $c->wait(function () use ($c, $server, $site, $id) {
            $deployment = $c->forge->deployment($server, $site, (int) $id);

            return in_array($deployment['status'] ?? null, self::IN_PROGRESS, true) ? null : $deployment;
        }, 'deployment', 'the deployment to finish');

        if (($finished['status'] ?? null) !== 'finished') {
            $log = $c->forge->deploymentLog($server, $site, (int) $id);
            $c->log("Deployment log (end):\n".Str::of($log)->trim()->substr(-3000));

            throw new RuntimeException("The deployment ended with status \"{$finished['status']}\". The end of its log is above.");
        }

        $commit = $finished['commit']['hash'] ?? null;
        $c->put('target.deployed_commit', $commit);
        $c->log('Deployed'.($commit ? ' commit '.substr($commit, 0, 10) : '').'.');
    }
}

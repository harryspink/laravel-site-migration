<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;

class WriteDeploymentScript extends Step
{
    public function label(): string
    {
        return 'Copy the deployment script';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return filled($c->snap('deployment_script.content')) ? null : 'the old site has no custom deployment script.';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();
        $content = (string) $c->snap('deployment_script.content');

        $current = $c->forge->deploymentScript($server, $site);

        if (trim((string) ($current['content'] ?? '')) === trim($content)) {
            $c->log('Already identical to the old site\'s script.');

            return;
        }

        $c->forge->updateDeploymentScript($server, $site, $content, $c->snap('deployment_script.auto_source'));
        $c->log('Deployment script written ('.substr_count($content, "\n").' lines).');
    }
}

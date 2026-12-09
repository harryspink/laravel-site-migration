<?php

namespace App\Migration\Steps;

use App\Enums\RunType;
use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;

class SmokeTestTarget extends Step
{
    public function label(): string
    {
        return 'Test the new site';
    }

    public function handle(MigrationContext $c): void
    {
        // Through the application itself: the health route touches neither the database nor Redis.
        $health = $c->targetApp()->health();

        if (! $health['database']) {
            throw new RuntimeException('The new site cannot reach its database: '.implode(' ', $health['errors']));
        }

        if ($health['redis'] === false) {
            throw new RuntimeException('The new site cannot reach Redis: '.implode(' ', $health['errors']));
        }

        if ($health['down']) {
            throw new RuntimeException('The new site is still in maintenance mode.');
        }

        if ($health['pending_migrations'] > 0) {
            $message = "{$health['pending_migrations']} migration(s) have not run on the new site.";

            if ($c->run->type === RunType::Final) {
                throw new RuntimeException($message);
            }

            $c->log('Note: '.$message);
        }

        $c->log('Database'.($health['redis'] ? ' and Redis' : '').' reachable from the application.');

        $ip = (string) ($c->targetServer()['ip_address'] ?? '');
        $https = (bool) ($c->targetSite()['https'] ?? false);
        $status = $c->probe->status($ip, $c->domain(), '/', $https);

        if ($status === null) {
            throw new RuntimeException("The new server did not answer a request for {$c->domain()} on {$ip}.");
        }

        if ($status >= 500) {
            throw new RuntimeException("The new site answered {$status} for /. Check its logs in Forge.");
        }

        $c->log(($https ? 'HTTPS' : 'HTTP')." request for / to {$ip} answered {$status}.");
    }
}

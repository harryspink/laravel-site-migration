<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;

class VerifySource extends Step
{
    public function label(): string
    {
        return 'Check the old site and its database';
    }

    public function handle(MigrationContext $c): void
    {
        $app = $c->sourceApp();

        if (! $app->exists()) {
            throw new RuntimeException("No Laravel application found at {$app->paths()->app} on the old server.");
        }

        $inspected = $app->inspect();
        $c->put('source.app', $inspected);
        $c->log(sprintf(
            'Laravel %s, queue: %s, cache: %s, session: %s, Redis prefix: "%s".',
            $inspected['laravel'] ?? '?',
            $inspected['queue']['driver'] ?? '?',
            $inspected['cache']['driver'] ?? '?',
            $inspected['session']['driver'] ?? '?',
            $inspected['redis']['prefix'] ?? '',
        ));

        $c->sourceMysql()->using(function ($mysql) use ($c) {
            $identity = $mysql->identity();
            $c->put('source.mysql', $identity);
            $c->log("MySQL {$identity['version']} on {$identity['hostname']}; ".count($mysql->tables()).' tables.');

            // The real dump command, without data: surfaces missing privileges now, not at cutover.
            $mysql->dryRunDump();
            $c->log('A test dump (structure only) succeeded.');
        });
    }
}

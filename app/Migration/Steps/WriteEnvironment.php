<?php

namespace App\Migration\Steps;

use App\Migration\EnvEditor;
use App\Migration\MigrationContext;
use App\Migration\Step;
use App\Migration\TargetPlan;
use RuntimeException;

class WriteEnvironment extends Step
{
    public function label(): string
    {
        return 'Write the .env with the new database details';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        $source = (string) $c->snap('env', '');

        // A database URL overrides the DB_* keys rewritten below, so the new site would
        // connect to whatever the URL names (the old server's database) and not to its
        // own copy. The review screen blocks on this, but the .env is read again at the
        // start of every run, so it is checked here too, where the file is written.
        foreach (['DB_URL', 'DATABASE_URL'] as $key) {
            if (filled(EnvEditor::make($source)->get($key))) {
                throw new RuntimeException(
                    "Refusing to write the .env: the old site now sets {$key}. A database URL overrides the database details this tool rewrites, so the new site would use the database the URL names instead of its own copy. Remove {$key} from the old site's .env, then retry."
                );
            }
        }

        $expected = TargetPlan::rewriteEnv($source, $c->state('target.db'));

        // Nothing but the database connection may differ from the old site's file.
        $unexpected = array_diff(EnvEditor::changedKeys($source, $expected), TargetPlan::REWRITTEN_KEYS);

        if ($unexpected !== []) {
            throw new RuntimeException('Refusing to write the .env: keys other than the database connection would change ('.implode(', ', $unexpected).').');
        }

        $c->forge->updateEnvironment($server, $site, $expected);

        // The write is asynchronous: read it back until Forge has applied it.
        $c->wait(
            fn () => EnvEditor::changedKeys($expected, $c->forge->environment($server, $site)) === [] ?: null,
            'resource',
            'the .env to be written',
        );

        $c->log('Written and read back. Changed from the old site: '.implode(', ', EnvEditor::changedKeys($source, $expected)).'.');
    }
}

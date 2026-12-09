<?php

namespace App\Migration\Guards;

use App\Migration\GuardFailed;
use App\Migration\MigrationContext;
use App\Ssh\DatabaseCopier;

/** The old database must be exactly as it was when it was copied. */
class SourceUnchanged implements Guard
{
    public function check(MigrationContext $c): void
    {
        $recorded = $c->state('window.fingerprint');

        if (! is_array($recorded)) {
            throw new GuardFailed('No fingerprint of the old database was recorded for this cutover.');
        }

        $now = $c->sourceMysql()->using(fn ($mysql) => $mysql->fingerprint((int) config('migrator.timeouts.database_copy')));
        $differences = DatabaseCopier::differences($recorded, $now);

        if ($differences !== []) {
            throw new GuardFailed(
                'The old database has changed since it was copied, so something is still writing to it: '
                .implode('; ', array_slice($differences, 0, 8))
            );
        }
    }
}

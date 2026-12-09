<?php

namespace App\Migration\Guards;

use App\Migration\GuardFailed;
use App\Migration\MigrationContext;

/** Proves the database about to be emptied is not the source database. */
class ServersDiffer implements Guard
{
    public function check(MigrationContext $c): void
    {
        if ($c->sourceServerId() === $c->targetServerId()) {
            throw new GuardFailed('Source and target are the same server.');
        }

        $source = $c->sourceMysql()->using(fn ($mysql) => $mysql->identity());
        $target = $c->targetMysql()->using(fn ($mysql) => $mysql->identity());

        if ($source['server_uuid'] === '' || $target['server_uuid'] === '') {
            throw new GuardFailed('Could not read the MySQL server id on one of the servers, so the two cannot be told apart.');
        }

        if ($source['server_uuid'] === $target['server_uuid']) {
            throw new GuardFailed("Source and target reach the same MySQL server ({$source['hostname']}). Refusing to empty it.");
        }
    }
}

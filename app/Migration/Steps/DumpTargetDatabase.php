<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;

/**
 * Rolling back returns to the old database, which has none of what was
 * written since cutover. This keeps a copy of the new database so those
 * writes can be recovered by hand.
 */
class DumpTargetDatabase extends Step
{
    public function label(): string
    {
        return 'Save a copy of the new database (data written since cutover)';
    }

    public function handle(MigrationContext $c): void
    {
        $mysql = $c->targetMysql();
        $file = 'forge-migrator/'.$mysql->database().'-'.now()->format('Ymd-His').'.sql.gz';

        $mysql->using(function ($mysql) use ($c, $file) {
            $c->targetSsh()->run(implode("\n", [
                'umask 077',
                'mkdir -p "$HOME/forge-migrator"',
                $mysql->dumpCommand().' > "$HOME/'.$file.'"',
                'ls -lh "$HOME/'.$file.'"',
            ]), (int) config('migrator.timeouts.database_copy'));
        });

        $c->put('rollback.dump', '~/'.$file);
        $c->log("Saved on the new server as ~/{$file} (owner: forge). It holds everything written to the new site since cutover; the old site will not have it.");
    }
}

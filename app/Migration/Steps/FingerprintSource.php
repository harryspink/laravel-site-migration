<?php

namespace App\Migration\Steps;

use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\Step;

/**
 * Records every table's row count and checksum before the copy. Comparing
 * again afterwards proves nothing wrote to the old database in between.
 */
class FingerprintSource extends Step
{
    public function label(): string
    {
        return 'Fingerprint the old database';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function handle(MigrationContext $c): void
    {
        $fingerprint = $c->sourceMysql()->using(
            fn ($mysql) => $mysql->fingerprint((int) config('migrator.timeouts.database_copy'))
        );

        $c->put('window.fingerprint', $fingerprint);
        $c->log(sprintf('%d tables, %s rows.', count($fingerprint), number_format(array_sum(array_column($fingerprint, 'rows')))));
    }
}

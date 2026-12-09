<?php

namespace App\Migration\Guards;

use App\Migration\Dormancy;
use App\Migration\GuardFailed;
use App\Migration\MigrationContext;

/** Nothing on the new site may process work before cutover. */
class TargetIsDormant implements Guard
{
    public function check(MigrationContext $c): void
    {
        $active = Dormancy::active($c);

        if ($active !== []) {
            throw new GuardFailed('The new site is not dormant: '.implode(', ', array_column($active, 'label')).'.');
        }
    }
}

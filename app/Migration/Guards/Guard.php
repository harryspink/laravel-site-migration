<?php

namespace App\Migration\Guards;

use App\Migration\GuardFailed;
use App\Migration\MigrationContext;

interface Guard
{
    /** @throws GuardFailed when the condition does not hold */
    public function check(MigrationContext $c): void;
}

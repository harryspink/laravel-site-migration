<?php

namespace App\Migration\Steps;

use App\Migration\Guards\SourceIsDown;
use App\Migration\Guards\SourceUnchanged;

/**
 * The same as ReopenTarget, at cutover: only once the old site is confirmed
 * down and its database is confirmed identical to what was copied.
 */
class BringTargetUp extends ReopenTarget
{
    public function label(): string
    {
        return 'Confirm the old site is unchanged, then bring the new site up';
    }

    public function guards(): array
    {
        return [SourceIsDown::class, SourceUnchanged::class];
    }
}

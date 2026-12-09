<?php

namespace App\Migration\Steps;

use App\Migration\Guards\SourceIsDown;

class ImportFinalDatabase extends ImportDatabase
{
    public function label(): string
    {
        return 'Copy the database to the new server (final copy) and verify it';
    }

    public function guards(): array
    {
        return [...parent::guards(), SourceIsDown::class];
    }

    protected function exact(): bool
    {
        return true;
    }
}

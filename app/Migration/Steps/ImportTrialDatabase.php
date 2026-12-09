<?php

namespace App\Migration\Steps;

class ImportTrialDatabase extends ImportDatabase
{
    public function label(): string
    {
        return 'Copy the database to the new server (trial copy)';
    }

    protected function exact(): bool
    {
        return false;
    }
}

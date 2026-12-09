<?php

namespace App\Models;

use App\Enums\StepStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['migration_run_id', 'position', 'step', 'label', 'status', 'log', 'error', 'started_at', 'finished_at'])]
class MigrationStep extends Model
{
    protected function casts(): array
    {
        return [
            'status' => StepStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'migration_run_id');
    }

    public function appendLog(string $line): void
    {
        $this->log = ($this->log ?? '').'['.now()->format('H:i:s').'] '.rtrim($line)."\n";
        $this->saveQuietly();
    }
}

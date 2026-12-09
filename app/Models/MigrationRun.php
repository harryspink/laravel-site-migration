<?php

namespace App\Models;

use App\Enums\RunStatus;
use App\Enums\RunType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

#[Fillable(['site_migration_id', 'user_id', 'type', 'status', 'options', 'heartbeat_at', 'started_at', 'finished_at'])]
class MigrationRun extends Model
{
    protected function casts(): array
    {
        return [
            'type' => RunType::class,
            'status' => RunStatus::class,
            'options' => 'array',
            'heartbeat_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function migration(): BelongsTo
    {
        return $this->belongsTo(SiteMigration::class, 'site_migration_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(MigrationStep::class)->orderBy('position');
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->options ?? [], $key, $default);
    }

    public function beat(): void
    {
        $this->forceFill(['heartbeat_at' => now()])->saveQuietly();
    }
}

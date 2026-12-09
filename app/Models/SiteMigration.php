<?php

namespace App\Models;

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;

#[Fillable([
    'user_id', 'status', 'domain',
    'source_server_id', 'source_server_name', 'source_site_id',
    'target_server_id', 'target_server_name', 'target_site_id',
    'options', 'snapshot', 'state', 'preflight',
    'source_alert', 'source_checked_at', 'rehearsed_at', 'cut_over_at', 'completed_at',
])]
class SiteMigration extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => MigrationStatus::class,
            'options' => 'array',
            'snapshot' => 'encrypted:array',
            'state' => 'encrypted:array',
            'preflight' => 'array',
            'source_checked_at' => 'datetime',
            'rehearsed_at' => 'datetime',
            'cut_over_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(MigrationRun::class)->orderByDesc('id');
    }

    /** The most recent run, as a relation, for lists. */
    public function lastRun(): HasOne
    {
        return $this->hasOne(MigrationRun::class)->latestOfMany();
    }

    public function latestRun(): ?MigrationRun
    {
        return $this->runs()->first();
    }

    /** A run that is queued, working, paused for input or failed and retryable. */
    public function openRun(): ?MigrationRun
    {
        return $this->runs()
            ->whereIn('status', [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting, RunStatus::Failed])
            ->first();
    }

    public function latestRunOf(RunType $type): ?MigrationRun
    {
        return $this->runs()->where('type', $type)->first();
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->options ?? [], $key, $default);
    }

    /**
     * Read from the state the engine keeps between steps: ids of everything
     * created on the target, credentials, and what cutover changed.
     */
    public function stateGet(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->state ?? [], $key, $default);
    }

    /** Write state and persist straight away, so a crash loses at most the step in progress. */
    public function statePut(string $key, mixed $value): void
    {
        $state = $this->state ?? [];
        Arr::set($state, $key, $value);

        $this->forceFill(['state' => $state])->save();
    }

    public function stateForget(string $key): void
    {
        $state = $this->state ?? [];
        Arr::forget($state, $key);

        $this->forceFill(['state' => $state])->save();
    }

    /** Dotted access into the snapshot of the source taken by SnapshotBuilder. */
    public function snap(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->snapshot ?? [], $key, $default);
    }
}

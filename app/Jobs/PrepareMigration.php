<?php

namespace App\Jobs;

use App\Enums\MigrationStatus;
use App\Migration\Preflight;
use App\Migration\Redactor;
use App\Migration\SnapshotBuilder;
use App\Migration\TargetPlan;
use App\Models\SiteMigration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads a site from Forge and runs the checks for a migration that has not
 * started yet. Only reads, unless $servers is set: then it also installs the
 * tool's SSH key on both servers and logs in to compare them.
 *
 * Results go to the migration's "preflight" column:
 *   status      reading | ready | failed
 *   error       why reading failed
 *   api         checks made through Forge alone
 *   servers     { status: running | done | failed, checks, untracked_files, app, error }
 */
class PrepareMigration implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $migrationId, public bool $servers = false) {}

    /** Mark the migration as being read, then queue the work. */
    public static function request(SiteMigration $migration, bool $servers = false): void
    {
        $preflight = $migration->preflight ?? [];
        $preflight['status'] = 'reading';
        $preflight['error'] = null;
        $preflight['requested_at'] = now()->toIso8601String();

        if ($servers) {
            $preflight['servers'] = ['status' => 'running'];
        }

        $migration->update(['preflight' => $preflight]);

        self::dispatch($migration->id, $servers);
    }

    public function handle(SnapshotBuilder $builder, Preflight $checks): void
    {
        $migration = SiteMigration::find($this->migrationId);

        if (! $migration || $migration->status !== MigrationStatus::Draft) {
            return;
        }

        $preflight = $migration->preflight ?? [];
        $redactor = new Redactor;

        try {
            $snapshot = $builder->build((int) $migration->source_server_id, (int) $migration->source_site_id);
            $redactor->addFromEnv($snapshot['env']);

            $options = $migration->options ?? [];
            $options['database'] = array_filter((array) ($options['database'] ?? [])) + TargetPlan::defaultDatabase((string) $snapshot['env']);

            $migration->update([
                'snapshot' => $snapshot,
                'options' => $options,
                'domain' => $snapshot['site']['name'] ?? $migration->domain,
                'source_server_name' => $snapshot['server']['name'] ?? $migration->source_server_name,
            ]);

            $preflight['api'] = $this->clean($checks->api($snapshot, (int) $migration->target_server_id, $options['database']), $redactor);
            $preflight['status'] = 'ready';
            $preflight['error'] = null;
            $preflight['checked_at'] = now()->toIso8601String();
        } catch (Throwable $e) {
            report($e);

            $preflight['status'] = 'failed';
            $preflight['error'] = $redactor->redact($e->getMessage());

            if ($this->servers) {
                $preflight['servers'] = ['status' => 'failed', 'error' => 'The site could not be read from Forge, so the servers were not checked.'];
            }

            $migration->update(['preflight' => $preflight]);

            return;
        }

        if ($this->servers) {
            try {
                $result = $checks->servers($snapshot, (int) $migration->target_server_id);

                $preflight['servers'] = [
                    'status' => 'done',
                    'checks' => $this->clean($result['checks'], $redactor),
                    'untracked_files' => $result['untracked_files'],
                    'app' => $result['app'],
                    'checked_at' => now()->toIso8601String(),
                ];
            } catch (Throwable $e) {
                report($e);

                $preflight['servers'] = ['status' => 'failed', 'error' => $redactor->redact($e->getMessage())];
            }
        }

        $migration->update(['preflight' => $preflight]);
    }

    /** The worker was killed or timed out. */
    public function failed(?Throwable $exception): void
    {
        $migration = SiteMigration::find($this->migrationId);

        if (! $migration) {
            return;
        }

        $preflight = $migration->preflight ?? [];

        if (($preflight['status'] ?? null) === 'reading') {
            $preflight['status'] = 'failed';
            $preflight['error'] = 'The check stopped unexpectedly: '.($exception?->getMessage() ?: 'unknown reason');
        }

        if (($preflight['servers']['status'] ?? null) === 'running') {
            $preflight['servers'] = ['status' => 'failed', 'error' => 'The check stopped unexpectedly.'];
        }

        $migration->update(['preflight' => $preflight]);
    }

    /**
     * @param  array<int, array<string, string>>  $checks
     * @return array<int, array<string, string>>
     */
    private function clean(array $checks, Redactor $redactor): array
    {
        return array_map(fn (array $check) => [
            ...$check,
            'title' => $redactor->redact($check['title']),
            'detail' => $redactor->redact($check['detail']),
        ], array_values($checks));
    }
}

<?php

namespace App\Jobs;

use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Migration\MigrationRunner;
use App\Models\MigrationRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunMigration implements ShouldQueue
{
    use Queueable;

    /**
     * The job may be put back on the queue while another worker finishes a
     * step for the same migration, so attempts are not limited. Steps are
     * still never retried automatically: a run that is not "pending" is left
     * alone, and any exception or timeout fails the job for good.
     */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /** Must stay below the queue connection's retry_after (see DB_QUEUE_RETRY_AFTER). */
    public int $timeout = 7200;

    public function __construct(public int $runId) {}

    public function handle(MigrationRunner $runner): void
    {
        $run = MigrationRun::find($this->runId);

        if ($run && ! $runner->execute($run)) {
            $this->release(10);
        }
    }

    /** The worker was killed or timed out mid-run. */
    public function failed(?Throwable $exception): void
    {
        $run = MigrationRun::find($this->runId);

        if (! $run || $run->status !== RunStatus::Running) {
            return;
        }

        $run->update(['status' => RunStatus::Failed]);

        $run->steps()->where('status', StepStatus::Running)->update([
            'status' => StepStatus::Failed,
            'error' => 'The worker stopped during this step: '.($exception?->getMessage() ?: 'unknown reason').'. Check the server state, then retry.',
        ]);
    }
}

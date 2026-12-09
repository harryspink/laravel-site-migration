<?php

namespace App\Migration;

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Forge\ForgeClient;
use App\Jobs\RunMigration;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\SiteMigration;
use App\Ssh\Ssh;
use App\Support\KeepAlive;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Starts, resumes and executes migration runs.
 *
 * A run is an ordered list of steps. Execution stops at the first step that
 * fails or needs a person; resuming picks up at that same step. Steps that
 * finished are never run again within a run.
 */
class MigrationRunner
{
    public function __construct(
        private readonly ForgeClient $forge,
        private readonly Ssh $ssh,
        private readonly SiteProbe $probe,
    ) {}

    /** Why this kind of run cannot start right now, or null if it can. */
    public function blockedReason(SiteMigration $migration, RunType $type): ?string
    {
        $busy = $migration->runs()->whereIn('status', [RunStatus::Pending, RunStatus::Running])->exists();

        if ($busy) {
            return 'Another run is in progress.';
        }

        $status = $migration->status;
        $goLiveStarted = (bool) $migration->stateGet('golive.started');

        $allowed = match ($type) {
            RunType::Rehearsal => in_array($status, [
                MigrationStatus::Draft, MigrationStatus::Rehearsing, MigrationStatus::Rehearsed, MigrationStatus::RolledBack,
            ], true),
            RunType::Final => $status === MigrationStatus::Rehearsed,
            RunType::Abort => $status === MigrationStatus::Finalizing && ! $goLiveStarted,
            RunType::Rollback => $status === MigrationStatus::CutOver || ($status === MigrationStatus::Finalizing && $goLiveStarted),
            RunType::Certificates => in_array($status, [MigrationStatus::CutOver, MigrationStatus::Completed], true),
            RunType::Complete => $status === MigrationStatus::CutOver,
            RunType::Discard => in_array($status, [
                MigrationStatus::Draft, MigrationStatus::Rehearsing, MigrationStatus::Rehearsed, MigrationStatus::RolledBack,
            ], true),
        };

        if ($allowed) {
            return null;
        }

        return match ($type) {
            RunType::Final => 'Run a successful rehearsal first.',
            RunType::Abort => $goLiveStarted
                ? 'The new site has started going live; use Roll back instead.'
                : 'There is no cutover in progress to abort.',
            RunType::Rollback => 'There is nothing to roll back: the site has not been cut over.',
            RunType::Discard => 'A site that is being cut over, or has been, cannot be discarded. Abort or roll back first.',
            default => "Not available while the migration is \"{$status->label()}\".",
        };
    }

    /** @param  array<string, mixed>  $options */
    public function start(SiteMigration $migration, RunType $type, ?int $userId = null, array $options = []): MigrationRun
    {
        $run = DB::transaction(function () use ($migration, $type, $userId, $options) {
            $migration->refresh();

            if ($reason = $this->blockedReason($migration, $type)) {
                throw new DomainException($reason);
            }

            // A failed or paused run is closed for good once something else starts,
            // so it can never be resumed over the top of newer work.
            $migration->runs()
                ->whereIn('status', [RunStatus::Failed, RunStatus::Waiting])
                ->update(['status' => RunStatus::Cancelled, 'finished_at' => now()]);

            $run = $migration->runs()->create([
                'user_id' => $userId,
                'type' => $type,
                'status' => RunStatus::Pending,
                'options' => $options,
            ]);

            foreach (Pipelines::for($type) as $position => $class) {
                $run->steps()->create([
                    'position' => $position,
                    'step' => $class,
                    'label' => app($class)->label(),
                    'status' => StepStatus::Pending,
                ]);
            }

            match ($type) {
                RunType::Rehearsal => $migration->update(['status' => MigrationStatus::Rehearsing]),
                RunType::Final => $migration->update(['status' => MigrationStatus::Finalizing]),
                default => null,
            };

            return $run;
        });

        RunMigration::dispatch($run->id);

        return $run;
    }

    /**
     * Continue a run that failed or is waiting for someone.
     *
     * @param  bool  $acknowledge  record "continue anyway" for the step that asked
     */
    public function resume(MigrationRun $run, bool $acknowledge = false): void
    {
        DB::transaction(function () use ($run, $acknowledge) {
            $run->refresh();

            if (! in_array($run->status, [RunStatus::Failed, RunStatus::Waiting], true)) {
                throw new DomainException('This run cannot be continued.');
            }

            $step = $run->steps()->whereIn('status', [StepStatus::Failed, StepStatus::Waiting, StepStatus::Running])->first();

            if ($step) {
                if ($acknowledge) {
                    $options = $run->options ?? [];
                    $options['acknowledged'] = array_values(array_unique([...($options['acknowledged'] ?? []), $step->step]));
                    $run->options = $options;
                }

                $step->update(['status' => StepStatus::Pending, 'error' => null]);
            }

            $run->status = RunStatus::Pending;
            $run->save();
        });

        RunMigration::dispatch($run->id);
    }

    /** Ask a working run to stop after the step it is on. */
    public function stop(MigrationRun $run): void
    {
        $run->refresh();

        if ($run->status->isActive()) {
            $run->update(['status' => RunStatus::Failed]);

            $run->steps()->where('status', StepStatus::Pending)->orderBy('position')->first()
                ?->update(['error' => 'Stopped by a user before this step.']);
        }
    }

    /**
     * Work through a run's steps.
     *
     * @return bool false when another worker is still busy with this migration
     *              (for example finishing the step it was on when a run was
     *              stopped); the caller should try again shortly
     */
    public function execute(MigrationRun $run): bool
    {
        // One worker per migration, however many jobs were queued.
        $lock = Cache::lock('migration-run:'.$run->site_migration_id, 4 * 3600);

        if (! $lock->get()) {
            return false;
        }

        try {
            $this->executeLocked($run);
        } finally {
            $lock->release();
        }

        return true;
    }

    /** Mark runs whose worker died (no heartbeat) as failed, so they can be retried. */
    public function failStale(): int
    {
        $cutoff = now()->subSeconds((int) config('migrator.timeouts.stale_run', 600));
        $count = 0;

        MigrationRun::query()
            ->where('status', RunStatus::Running)
            ->where(fn ($query) => $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', $cutoff))
            ->get()
            ->each(function (MigrationRun $run) use (&$count) {
                $run->update(['status' => RunStatus::Failed]);

                $run->steps()->where('status', StepStatus::Running)->update([
                    'status' => StepStatus::Failed,
                    'error' => 'The worker stopped responding during this step. Check the server state, then retry.',
                ]);

                // The dead worker still holds the migration's lock; without this a retry would wait hours for it.
                Cache::lock('migration-run:'.$run->site_migration_id)->forceRelease();

                $count++;
            });

        return $count;
    }

    private function executeLocked(MigrationRun $run): void
    {
        $run->refresh();

        if ($run->status !== RunStatus::Pending) {
            return;
        }

        $run->update([
            'status' => RunStatus::Running,
            'started_at' => $run->started_at ?? now(),
            'heartbeat_at' => now(),
        ]);

        $migration = $run->migration;
        $redactor = $this->redactorFor($migration);

        foreach ($run->steps()->get() as $step) {
            if ($step->status->isSettled()) {
                continue;
            }

            $status = $run->fresh()->status;

            if ($status === RunStatus::Pending) {
                // Stopped and then continued while the previous step was still working: carry on.
                $run->update(['status' => RunStatus::Running]);
            } elseif ($status !== RunStatus::Running) {
                // Stopped from the page, or closed because another run was started.
                return;
            }

            if (! $this->runStep($run, $migration, $step, $redactor)) {
                return;
            }
        }

        $run->update(['status' => RunStatus::Succeeded, 'finished_at' => now()]);

        $this->applyOutcome($migration, $run->type);
    }

    /** @return bool whether the run should carry on to the next step */
    private function runStep(MigrationRun $run, SiteMigration $migration, MigrationStep $step, Redactor $redactor): bool
    {
        $step->update(['status' => StepStatus::Running, 'started_at' => now(), 'finished_at' => null, 'error' => null]);
        $run->beat();

        $context = new MigrationContext($migration, $run, $this->forge, $this->ssh, $this->probe, $redactor, $step);

        // Long commands on a server log nothing; this keeps the run's heartbeat going meanwhile.
        KeepAlive::using(fn () => $run->beat());

        try {
            if (! class_exists($step->step)) {
                throw new DomainException("Unknown step {$step->step}; this run was created by an older version of the tool.");
            }

            /** @var Step $instance */
            $instance = app($step->step);

            if ($reason = $instance->skipReason($context)) {
                $context->log('Skipped: '.$reason);
                $step->update(['status' => StepStatus::Skipped, 'finished_at' => now()]);

                return true;
            }

            foreach ($instance->guards() as $guard) {
                app($guard)->check($context);
            }

            $instance->handle($context);

            $step->update(['status' => StepStatus::Done, 'finished_at' => now()]);

            return true;
        } catch (NeedsAttention $e) {
            $step->update([
                'status' => StepStatus::Waiting,
                'error' => ($e->acknowledgeable ? '[ack] ' : '').$redactor->redact($e->getMessage()),
            ]);
            $run->update(['status' => RunStatus::Waiting]);
        } catch (Throwable $e) {
            report($e);

            $step->update([
                'status' => StepStatus::Failed,
                'error' => Str::limit($redactor->redact($e->getMessage()), 4000),
                'finished_at' => now(),
            ]);
            $run->update(['status' => RunStatus::Failed]);
        } finally {
            KeepAlive::using(null);
        }

        return false;
    }

    private function applyOutcome(SiteMigration $migration, RunType $type): void
    {
        match ($type) {
            RunType::Rehearsal => $migration->update(['status' => MigrationStatus::Rehearsed, 'rehearsed_at' => now()]),
            RunType::Final => $migration->update(['status' => MigrationStatus::CutOver, 'cut_over_at' => now(), 'source_alert' => null]),
            RunType::Abort => $migration->update(['status' => MigrationStatus::Rehearsed]),
            RunType::Rollback => $migration->update(['status' => MigrationStatus::RolledBack, 'cut_over_at' => null, 'source_alert' => null]),
            RunType::Complete => $migration->update(['status' => MigrationStatus::Completed, 'completed_at' => now(), 'source_alert' => null]),
            RunType::Discard => $migration->update(['status' => MigrationStatus::Discarded]),
            RunType::Certificates => null,
        };
    }

    private function redactorFor(SiteMigration $migration): Redactor
    {
        return (new Redactor)
            ->addFromEnv($migration->snap('env'))
            ->add(
                TargetPlan::sourceDatabase((string) $migration->snap('env', ''))['password'],
                $migration->stateGet('target.db.password'),
            );
    }
}

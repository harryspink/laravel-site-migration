<?php

namespace App\Migration\Steps;

use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\QueueTargets;
use App\Migration\Step;
use App\Ssh\RemoteRedis;

/**
 * Workers stop taking jobs in maintenance mode, so jobs queued just before
 * the site went down would sit in the old Redis for ever. A one-off worker,
 * forced to run in maintenance mode and given the same patience as the
 * site's own workers, runs them to completion.
 */
class DrainSourceQueues extends Step
{
    public function label(): string
    {
        return 'Run the jobs still queued on the old site';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function skipReason(MigrationContext $c): ?string
    {
        if ($c->run->option('skip_drain')) {
            return 'skipping the drain was chosen for this cutover.';
        }

        return $this->targets($c) === [] ? 'the site has no queues outside the database (jobs in the database travel with it).' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $app = $c->sourceApp();
        $targets = $this->targets($c);
        $limit = (int) config('migrator.timeouts.queue_drain');

        foreach ($targets as $target) {
            $queues = implode(',', $target['queue']);

            $pending = collect($app->queueSizes([$target]))->sum('ready');

            if ($pending === 0) {
                $c->log("{$target['connection']}:{$queues} is empty.");

                continue;
            }

            $c->log("Running {$pending} job(s) on {$target['connection']}:{$queues}.");

            $result = $app->tryArtisan(sprintf(
                'queue:work %s --queue=%s --force --stop-when-empty --timeout=%d --tries=%d --memory=%d --max-time=%d --no-interaction',
                escapeshellarg($target['connection']),
                escapeshellarg($queues),
                max(1, $target['timeout']),
                max(1, $target['tries']),
                max(64, $target['memory']),
                $limit,
            ), $limit + 120);

            if ($result->failed()) {
                $c->log('The worker exited with '.$result->exitCode.': '.substr(trim($result->output), -500));
            }
        }

        $sizes = collect($app->queueSizes($targets));
        $ready = $sizes->sum('ready');
        $delayed = $sizes->sum('delayed');

        // A Redis that is not on the old server itself is the one the new site will use too.
        if (RemoteRedis::remoteHosts((array) $c->state('source.app', [])) !== []) {
            $c->put('window.left_behind', ['ready' => 0, 'delayed' => 0]);
            $c->log(($ready + $delayed) > 0
                ? "{$ready} queued and {$delayed} delayed job(s) remain. The new site uses the same Redis, so its workers will run them."
                : 'The queues are empty.');

            return;
        }

        $c->put('window.left_behind', ['ready' => $ready, 'delayed' => $delayed]);

        if ($delayed > 0) {
            $c->log("{$delayed} delayed job(s) are scheduled for later and will stay behind in the old Redis; they will not run on the new server.");
        }

        if ($ready > 0 && ! $c->acknowledged()) {
            throw new NeedsAttention(
                "{$ready} job(s) are still queued on the old site after {$limit}s. Check again to run the drain once more, or continue anyway and leave them behind.",
                acknowledgeable: true,
            );
        }

        $c->log($ready > 0 ? "{$ready} queued job(s) left behind by choice." : 'The queues are empty.');
    }

    /** Queues that do not live in the database. */
    private function targets(MigrationContext $c): array
    {
        return array_values(array_filter(
            QueueTargets::from((array) $c->state('source.app', []), (array) $c->snap('background_processes', [])),
            fn (array $target) => ! in_array($target['driver'], ['database', 'sync', 'null'], true),
        ));
    }
}

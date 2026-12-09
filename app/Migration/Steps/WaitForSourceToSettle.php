<?php

namespace App\Migration\Steps;

use App\Forge\ForgeTimeoutException;
use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\QueueTargets;
use App\Migration\Step;

/**
 * Maintenance mode stops new requests and scheduled tasks, but not the
 * commands and jobs that were already running. Wait for those.
 */
class WaitForSourceToSettle extends Step
{
    public function label(): string
    {
        return 'Wait for running commands and jobs on the old site to finish';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function handle(MigrationContext $c): void
    {
        $app = $c->sourceApp();
        $targets = QueueTargets::from((array) $c->state('source.app', []), (array) $c->snap('background_processes', []));
        $busy = [];

        $check = function () use ($app, $targets, &$busy) {
            $busy = $app->runningCommands();

            foreach ($targets ? $app->queueSizes($targets) : [] as $queue) {
                if ($queue['reserved'] > 0) {
                    $busy[] = "{$queue['reserved']} job(s) in progress on {$queue['connection']}:{$queue['queue']}";
                }
            }

            return $busy === [] ?: null;
        };

        try {
            $c->wait($check, 'in_flight', 'running work on the old site to finish');
        } catch (ForgeTimeoutException) {
            if (! $c->acknowledged()) {
                throw new NeedsAttention(
                    "Still running on the old site:\n".implode("\n", array_slice($busy, 0, 15))
                    ."\n\nCheck again once they have finished (or after stopping them on the server), or continue anyway — the copy is verified afterwards, so anything still writing will be caught.",
                    acknowledgeable: true,
                );
            }

            $c->log('Continuing with work still running: '.implode('; ', array_slice($busy, 0, 15)));

            return;
        }

        $c->log('No commands or jobs are running on the old site.');
    }
}

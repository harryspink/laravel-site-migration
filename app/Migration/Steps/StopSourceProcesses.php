<?php

namespace App\Migration\Steps;

use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\Step;
use Throwable;

/**
 * Stops the old site's workers and daemons (Horizon and Pulse included).
 * Maintenance mode alone leaves them running, and custom daemons ignore it.
 * Stopped, not deleted: abort and rollback start them again.
 */
class StopSourceProcesses extends Step
{
    public function label(): string
    {
        return 'Stop the old site\'s background processes';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $this->processIds($c) === [] ? 'the old site has no background processes.' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->sourceServerId();

        foreach ($this->processIds($c) as $id) {
            // Recorded before acting, so a crash here still knows what to restart.
            $stopped = (array) $c->state('window.stopped_processes', []);
            $c->put('window.stopped_processes', array_values(array_unique([...$stopped, $id])));

            try {
                $c->forge->backgroundProcessAction($server, $id, 'stop');

                $c->wait(
                    fn () => in_array($c->forge->backgroundProcess($server, $id)['status'] ?? null, ['stopped', 'exited', 'fatal'], true) ?: null,
                    'resource',
                    "process {$id} to stop",
                );

                $c->log("Stopped process {$id}.");
            } catch (Throwable $e) {
                // Not fatal: the copy is verified afterwards, which catches anything still writing.
                $c->log("Could not stop process {$id}: ".$e->getMessage());
            }
        }
    }

    /** @return array<int, int> */
    private function processIds(MigrationContext $c): array
    {
        return collect($c->snap('background_processes', []))->pluck('id')
            ->push($c->snap('integrations.horizon.process_id'))
            ->push($c->snap('integrations.pulse.process_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}

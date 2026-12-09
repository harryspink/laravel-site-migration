<?php

namespace App\Migration\Steps;

use App\Forge\ForgeException;
use App\Migration\Guards\TargetNotLive;
use App\Migration\MigrationContext;
use App\Migration\Step;

/**
 * Removes what this migration created on the new server — and only that:
 * each id was recorded when the tool created the resource. Nothing on the
 * old server is touched.
 */
class DeleteTargetResources extends Step
{
    public function label(): string
    {
        return 'Delete the site, database and database user created on the new server';
    }

    public function guards(): array
    {
        return [TargetNotLive::class];
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $timeout = (int) config('migrator.timeouts.site_install');

        if (($site = $c->state('target.site_id')) && $c->state('intent.site')) {
            $this->delete(fn () => $c->forge->deleteSite($server, (int) $site));
            $c->forge->waitUntilGone(fn () => $c->forge->site((int) $site), $timeout, 'the site');
            $c->log("Site {$c->domain()} deleted from the new server.");
            $c->forget('target.site_id');
            $c->migration->update(['target_site_id' => null]);
        }

        if (($user = $c->state('target.database_user_id')) && $c->state('intent.database_user')) {
            $this->delete(fn () => $c->forge->deleteDatabaseUser($server, (int) $user));
            $c->forge->waitUntilGone(fn () => $c->forge->databaseUser($server, (int) $user), $timeout, 'the database user');
            $c->log('Database user deleted.');
            $c->forget('target.database_user_id');
        }

        if (($database = $c->state('target.database_id')) && $c->state('intent.database')) {
            $this->delete(fn () => $c->forge->deleteDatabase($server, (int) $database));
            $c->forge->waitUntilGone(fn () => $c->forge->database($server, (int) $database), $timeout, 'the database');
            $c->log('Database deleted.');
            $c->forget('target.database_id');
        }

        $c->forget('intent');
        $c->forget('target.db');
        $c->log('The old site was not changed.');
    }

    private function delete(callable $delete): void
    {
        try {
            $delete();
        } catch (ForgeException $e) {
            // Already gone is fine.
            if (! $e->isNotFound()) {
                throw $e;
            }
        }
    }
}

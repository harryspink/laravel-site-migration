<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;

class PrepareTargetApp extends Step
{
    public function label(): string
    {
        return 'Run migrations on the new site (none are expected)';
    }

    public function handle(MigrationContext $c): void
    {
        $app = $c->targetApp();

        // Both sites run the same commit, so the imported schema should already be current.
        $result = $app->tryArtisan('migrate --force --no-interaction', 600);
        $c->log(trim($result->output) ?: 'No output.');

        if ($result->failed()) {
            throw new RuntimeException('`php artisan migrate --force` failed on the new site.');
        }

        if ($c->forge->integration($c->targetServerId(), $c->targetSiteId(), 'octane')['enabled']) {
            // Octane keeps the application in memory; make it pick up the new data.
            $app->tryArtisan('octane:reload');
            $c->log('Octane reloaded.');
        }
    }
}

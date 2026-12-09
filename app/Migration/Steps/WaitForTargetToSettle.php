<?php

namespace App\Migration\Steps;

use App\Forge\ForgeTimeoutException;
use App\Migration\MigrationContext;
use App\Migration\Step;

class WaitForTargetToSettle extends Step
{
    public function label(): string
    {
        return 'Wait for running commands on the new site to finish';
    }

    public function handle(MigrationContext $c): void
    {
        $app = $c->targetApp();
        $busy = [];

        try {
            $c->wait(function () use ($app, &$busy) {
                $busy = $app->runningCommands();

                return $busy === [] ?: null;
            }, 'in_flight', 'running work on the new site to finish');

            $c->log('Nothing is running on the new site.');
        } catch (ForgeTimeoutException) {
            // Rolling back matters more than waiting for these.
            $c->log('Still running, carrying on regardless: '.implode('; ', array_slice($busy, 0, 10)));
        }
    }
}

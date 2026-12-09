<?php

namespace App\Migration\Steps;

use App\Forge\ForgeTimeoutException;
use App\Migration\ForgeOps;
use App\Migration\Guards\SourceIsDown;
use App\Migration\Guards\TargetIsDormant;
use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;

/** The downtime window opens here. Everything this changes is recorded so it can be put back. */
class TakeSourceDown extends Step
{
    public function label(): string
    {
        return 'Take the old site down (maintenance mode) and confirm it';
    }

    public function guards(): array
    {
        return [TargetIsDormant::class];
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->sourceServerId();
        $site = $c->sourceSiteId();

        $c->put('window.started', true);

        // A push during the window must not deploy the old site and bring it back up.
        if ($c->state('window.push_to_deploy') === null) {
            $c->put('window.push_to_deploy', (bool) ($c->forge->site($site)['quick_deploy'] ?? false));
        }

        if ($c->state('window.push_to_deploy')) {
            ForgeOps::setPushToDeploy($c, $server, $site, false);
            $c->log('Push-to-deploy turned off on the old site.');
        }

        $c->put('window.maintenance', true);
        ForgeOps::setMaintenance($c, $server, $site, true);
        $c->log('Forge reports the old site in maintenance mode.');

        try {
            $c->wait(fn () => SourceIsDown::problem($c) === null ?: null, 'resource', 'the old site to answer 503');
        } catch (ForgeTimeoutException) {
            throw new RuntimeException(SourceIsDown::problem($c) ?? 'The old site could not be confirmed down.');
        }

        $c->put('window.down_at', now()->toIso8601String());
        $c->log('Confirmed: an ordinary request to the old server returns 503.');
    }
}

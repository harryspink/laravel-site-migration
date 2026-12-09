<?php

namespace App\Migration\Steps;

use App\Migration\Dormancy;
use App\Migration\EnvEditor;
use App\Migration\ForgeOps;
use App\Migration\MigrationContext;
use App\Migration\Step;
use RuntimeException;

/**
 * Octane, Reverb and Inertia SSR serve requests, so the new site needs
 * them to behave like the old one during rehearsal. They do no work of
 * their own, unlike the scheduler or Horizon, which wait for cutover.
 */
class EnableServingIntegrations extends Step
{
    public function label(): string
    {
        return 'Enable Octane, Reverb and Inertia SSR as on the old site';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        foreach (array_keys(Dormancy::SERVING) as $key) {
            if ($c->snap("integrations.{$key}.enabled")) {
                return null;
            }
        }

        return 'the old site uses none of them.';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        if ($c->snap('integrations.octane.enabled')) {
            $engine = EnvEditor::make((string) $c->snap('env', ''))->get('OCTANE_SERVER') ?: $c->state('source.app.octane.server');

            if (! in_array($engine, ['swoole', 'roadrunner', 'frankenphp'], true)) {
                throw new RuntimeException('The old site runs Octane but its server type could not be determined. Set OCTANE_SERVER in the old site\'s .env (swoole, roadrunner or frankenphp) and retry.');
            }

            ForgeOps::setIntegration($c, $server, $site, 'octane', true, [
                'port' => (string) ($c->snap('integrations.octane.port') ?: 8000),
                'server' => $engine,
            ]);
            $c->log("Octane enabled ({$engine}).");
        }

        if ($c->snap('integrations.reverb.enabled')) {
            ForgeOps::setIntegration($c, $server, $site, 'reverb', true, [
                'host' => (string) $c->snap('integrations.reverb.host'),
                'port' => (string) ($c->snap('integrations.reverb.port') ?: 8080),
                'connections' => (int) ($c->snap('integrations.reverb.connections') ?: 1000),
            ]);
            $c->log('Reverb enabled.');
        }

        if ($c->snap('integrations.inertia.enabled')) {
            ForgeOps::setIntegration($c, $server, $site, 'inertia', true);
            $c->log('Inertia SSR enabled.');
        }
    }
}

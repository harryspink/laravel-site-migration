<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;

class AddAliasDomains extends Step
{
    public function label(): string
    {
        return 'Add alias domains';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return collect($c->snap('domains', []))->where('type', 'alias')->isEmpty() ? 'the site has no alias domains.' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        $existing = collect($c->forge->domains($server, $site))->pluck('name')->all();

        foreach (collect($c->snap('domains', []))->where('type', 'alias') as $domain) {
            if (in_array($domain['name'], $existing, true)) {
                $c->log("{$domain['name']} is already on the new site.");

                continue;
            }

            $c->forge->createDomain($server, $site, [
                'name' => $domain['name'],
                'allow_wildcard_subdomains' => (bool) ($domain['allow_wildcard_subdomains'] ?? false),
                'www_redirect_type' => $domain['www_redirect_type'] ?? 'none',
            ]);
            $c->log("Added {$domain['name']}.");
        }

        $wanted = collect($c->snap('domains', []))->pluck('name');

        $c->wait(function () use ($c, $server, $site, $wanted) {
            $domains = collect($c->forge->domains($server, $site));

            $ready = $wanted->every(fn (string $name) => in_array(
                $domains->firstWhere('name', $name)['status'] ?? null,
                ['enabled', 'securing'],
                true,
            ));

            return $ready ?: null;
        }, 'resource', 'the alias domains to be connected');
    }
}

<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\SiteProbe;
use App\Migration\Step;
use RuntimeException;

class CheckCutoverReadiness extends Step
{
    public function label(): string
    {
        return 'Check both sites are ready for cutover';
    }

    public function handle(MigrationContext $c): void
    {
        if ($c->snap('integrations.maintenance.enabled')) {
            throw new NeedsAttention('The old site is already in maintenance mode. Take it out of maintenance mode in Forge first, so the tool controls the downtime window from a known state, then continue.');
        }

        if (! $c->sourceApp()->exists()) {
            throw new RuntimeException("No Laravel application found at {$c->sourcePaths()->app} on the old server.");
        }

        if (! $c->targetApp()->exists()) {
            throw new RuntimeException('The new site is not deployed. Run the rehearsal again.');
        }

        // Fresh view of the application's queues for the drain later on.
        $c->put('source.app', $c->sourceApp()->inspect());

        $records = $c->probe->dns($c->domain());
        $ttl = collect($records)->max('ttl') ?? 0;
        $limit = (int) config('migrator.max_dns_ttl');

        $c->log($records === []
            ? "No A record found for {$c->domain()}."
            : "{$c->domain()} resolves to ".collect($records)->pluck('ip')->implode(', ')." (TTL {$ttl}s).");

        // Behind Cloudflare or another proxy the switch is made there, and a DNS TTL has no part in it.
        $front = SiteProbe::front(array_column($records, 'ip'), $c->sourceServer()['ip_address'] ?? null, null);

        if (in_array($front, ['cloudflare', 'proxy'], true)) {
            $c->log(($front === 'cloudflare' ? 'The name is behind Cloudflare' : 'Something sits in front of the name (a proxy, CDN or load balancer)')
                .': visitors move when its origin is changed to the new server, without waiting for DNS.');

            return;
        }

        if ($ttl > $limit && ! $c->acknowledged()) {
            throw new NeedsAttention(
                "The DNS TTL for {$c->domain()} is {$ttl}s. After you switch DNS, visitors can keep reaching the old server — and its maintenance page — for up to that long. Lower the TTL to {$limit}s or less and wait for the old TTL to expire, or continue anyway.",
                acknowledgeable: true,
            );
        }
    }
}

<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\SiteProbe;
use App\Migration\Step;
use App\Migration\TrafficCheck;
use RuntimeException;

/**
 * Once visitors reach the new server: replace the cloned certificates,
 * which never renew, with Let's Encrypt ones that do.
 */
class IssueCertificates extends Step
{
    public function __construct(private readonly TrafficCheck $traffic) {}

    public function label(): string
    {
        return 'Issue Let\'s Encrypt certificates on the new server';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();
        $ip = (string) ($c->targetServer()['ip_address'] ?? '');

        $domains = $c->forge->domains($server, $site);

        // Let's Encrypt checks a name with a request of its own (HTTP-01), which has to end up on the new server.
        if ($c->acknowledged()) {
            $c->log('Asking for certificates without waiting for the check that visitors reach the new server, by choice.');
        } elseif ($waiting = $this->notArriving($c, array_column($domains, 'name'), $ip)) {
            throw new NeedsAttention($this->explain($waiting, $ip), acknowledgeable: true);
        }

        foreach ($domains as $domain) {
            $active = $c->forge->activeCertificate($server, $site, (int) $domain['id']);

            if ($active && $this->renews($c, $domain, $active)) {
                $c->log("{$domain['name']} already has an active Let's Encrypt certificate.");

                continue;
            }

            $certificate = $c->forge->createCertificate($server, $site, (int) $domain['id'], [
                'type' => 'letsencrypt',
                'letsencrypt' => ['verification_method' => 'http-01', 'key_type' => 'ecdsa'],
            ]);

            $id = (int) ($certificate['id'] ?? 0);

            if (! $id) {
                throw new RuntimeException("Forge accepted the certificate request for {$domain['name']} but returned no id. Check the domain in Forge.");
            }

            $c->put('target.issued_certificates', array_values(array_unique([
                ...(array) $c->state('target.issued_certificates', []),
                $id,
            ])));

            $c->log("Certificate requested for {$domain['name']}.");

            $issued = $c->wait(function () use ($c, $server, $site, $domain, $id) {
                $certificate = $c->forge->certificate($server, $site, (int) $domain['id'], $id);

                if (str_starts_with((string) ($certificate['status'] ?? ''), 'failed')) {
                    throw new RuntimeException("Let's Encrypt could not issue a certificate for {$domain['name']} (status: {$certificate['status']}). Check the domain in Forge.");
                }

                return ($certificate['request_status'] ?? null) === 'created' && ($certificate['status'] ?? null) === 'installed' ? $certificate : null;
            }, 'resource', "the certificate for {$domain['name']} to be issued");

            if (! ($issued['active'] ?? false)) {
                $c->forge->certificateAction($server, $site, (int) $domain['id'], $id, 'enable');

                $c->wait(
                    fn () => ($c->forge->activeCertificate($server, $site, (int) $domain['id'])['id'] ?? null) === $id ?: null,
                    'resource',
                    "the certificate for {$domain['name']} to be activated",
                );
            }

            $c->log("{$domain['name']} now uses a Let's Encrypt certificate, which renews by itself.");
        }
    }

    /**
     * The names whose visitors do not end up on the new server.
     *
     * A name that resolves to the new server is there. One that resolves to
     * Cloudflare or another proxy says nothing either way, so a test file is
     * requested through it.
     *
     * @param  array<int, string>  $names
     * @return array<string, array{front: string, ips: array<int, string>, answer: ?string}>
     */
    private function notArriving(MigrationContext $c, array $names, string $ip): array
    {
        $routes = [];

        foreach ($names as $name) {
            $ips = array_column($c->probe->dns($name), 'ip');
            $routes[$name] = ['front' => SiteProbe::front($ips, $c->sourceServer()['ip_address'] ?? null, $ip), 'ips' => $ips, 'answer' => null];
        }

        $fronted = array_keys(array_filter($routes, fn (array $route) => in_array($route['front'], ['cloudflare', 'proxy'], true)));
        $results = $fronted === [] ? [] : $this->traffic->reaching($c->targetApp(), $fronted);

        foreach ($results as $name => $result) {
            if ($result['reaches'] === true) {
                $c->log(sprintf(
                    '%s resolves to %s (%s), and a request for it reached the new server.',
                    $name,
                    $routes[$name]['front'] === 'cloudflare' ? 'Cloudflare' : 'a proxy',
                    implode(', ', $routes[$name]['ips']),
                ));
                $routes[$name]['front'] = 'new';
            } else {
                $routes[$name]['answer'] = TrafficCheck::describe($result);
            }
        }

        return array_filter($routes, fn (array $route) => $route['front'] !== 'new');
    }

    /** @param  array<string, array{front: string, ips: array<int, string>, answer: ?string}>  $waiting */
    private function explain(array $waiting, string $ip): string
    {
        $lines = [];
        $advice = [];

        foreach ($waiting as $name => $route) {
            $where = implode(', ', $route['ips']);

            $lines[] = '- '.$name.match ($route['front']) {
                'cloudflare' => " is behind Cloudflare ({$where}). A request for it {$route['answer']}.",
                'proxy' => " resolves to {$where}, which is neither server, so something sits in front of it. A request for it {$route['answer']}.",
                'old' => " still resolves to the old server ({$where}).",
                default => ' has no A record.',
            };

            $advice[$route['front']] = match ($route['front']) {
                'cloudflare' => "In Cloudflare's DNS settings, set the A record to {$ip} and leave it proxied. That takes effect within seconds; public DNS goes on showing Cloudflare's addresses.",
                'proxy' => "Change the server that the proxy, CDN or load balancer passes requests to (its origin) to {$ip}.",
                default => "Point the A record at {$ip} and wait for the old record to expire.",
            };
        }

        return "Visitors to these names do not reach the new server ({$ip}) yet. Let's Encrypt checks each name with a request of its own, so it cannot issue a certificate until they do:\n\n"
            .implode("\n", $lines)."\n\n"
            .implode("\n", array_unique($advice))."\n\n"
            .'Then check again. If the change is made and this check is still wrong (a firewall rule at a proxy can refuse the tool\'s request), continue anyway: Forge reports it if Let\'s Encrypt cannot reach the site.';
    }

    /**
     * Is the active certificate one that renews by itself? One this step
     * issued does. Any other counts only if no clone was ever asked for on
     * that name: a clone looks the same in Forge but never renews.
     *
     * @param  array<string, mixed>  $domain
     * @param  array<string, mixed>  $active
     */
    private function renews(MigrationContext $c, array $domain, array $active): bool
    {
        if (in_array((int) $active['id'], (array) $c->state('target.issued_certificates', []), true)) {
            return true;
        }

        return ($active['type'] ?? null) === 'letsencrypt'
            && ! in_array((int) $active['id'], (array) $c->state('target.cloned_certificates', []), true)
            && ! in_array($domain['name'], (array) $c->state('intent.cloned_certificates', []), true);
    }
}

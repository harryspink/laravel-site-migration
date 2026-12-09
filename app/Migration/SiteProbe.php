<?php

namespace App\Migration;

use App\Support\Cloudflare;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Looks at a site from outside.
 *
 * Mostly by sending an HTTP request for a hostname to a specific server IP,
 * whatever DNS says: that is how the tool looks at the old and the new
 * server separately while they both answer for the same domain. Also by
 * asking the way a visitor would (publicGet), and by reading the name's
 * A records.
 */
class SiteProbe
{
    private const MAX_REDIRECTS = 5;

    /**
     * The HTTP status a visitor would end up with, or null if the server
     * could not be reached.
     *
     * Redirects are followed only while they stay on the site itself (the
     * same hostname or its www twin, over http or https), and every hop is
     * sent to the same IP. Nginx answers such redirects before the
     * application is asked: a site whose bare domain redirects to www would
     * otherwise report 301 whether it is up or in maintenance mode.
     */
    public function status(string $ip, string $host, string $path = '/', bool $https = false): ?int
    {
        $url = ($https ? 'https' : 'http').'://'.$host.'/'.ltrim($path, '/');
        $own = self::ownHosts($host);
        $status = null;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            try {
                $response = $this->fetch($ip, $url);
            } catch (ConnectionException) {
                return null;
            }

            $status = $response->status();
            $next = self::sameSiteRedirect($url, $status, $response->header('Location'), $own);

            if ($next === null) {
                break;
            }

            $url = $next;
        }

        return $status;
    }

    /**
     * Where a redirect leads, if that is still this site; null for anything
     * else (not a redirect, another host, an unusual port).
     *
     * @param  array<int, string>  $own  hostnames that belong to the site
     */
    public static function sameSiteRedirect(string $from, int $status, ?string $location, array $own): ?string
    {
        if (! in_array($status, [301, 302, 303, 307, 308], true) || blank($location)) {
            return null;
        }

        if (str_starts_with($location, '/') && ! str_starts_with($location, '//')) {
            return parse_url($from, PHP_URL_SCHEME).'://'.parse_url($from, PHP_URL_HOST).$location;
        }

        $scheme = strtolower((string) parse_url($location, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($location, PHP_URL_HOST));
        $port = parse_url($location, PHP_URL_PORT);

        if (! in_array($scheme, ['http', 'https'], true) || ! in_array($host, $own, true)) {
            return null;
        }

        if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
            return null;
        }

        return $location;
    }

    /** @return array<int, string> the hostname and its www twin */
    public static function ownHosts(string $host): array
    {
        $host = strtolower($host);
        $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;

        return [$host, $twin];
    }

    /**
     * What the public gets for a URL, wherever DNS and anything in front of
     * the site send the request. Redirects are followed while they stay on
     * the site itself. Null when nothing answered.
     *
     * The certificate is not checked: what matters here is which server
     * answers, and a name may well be asked for before its certificate is
     * in order.
     *
     * @return array{status: int, body: string}|null
     */
    public function publicGet(string $url): ?array
    {
        $own = self::ownHosts((string) parse_url($url, PHP_URL_HOST));
        $response = null;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            try {
                $response = $this->fetch(null, $url);
            } catch (ConnectionException) {
                return null;
            }

            $next = self::sameSiteRedirect($url, $response->status(), $response->header('Location'), $own);

            if ($next === null) {
                break;
            }

            $url = $next;
        }

        return ['status' => $response->status(), 'body' => substr($response->body(), 0, 4096)];
    }

    /**
     * What a name's addresses say about where it leads:
     *
     *   new          straight to the new server
     *   old          straight to the old server
     *   cloudflare   to Cloudflare, which passes requests on to a server it was told about
     *   proxy        somewhere else: another proxy, a CDN or a load balancer
     *   none         nowhere, there is no A record
     *
     * @param  array<int, string>  $ips
     */
    public static function front(array $ips, ?string $oldIp, ?string $newIp): string
    {
        return match (true) {
            $ips === [] => 'none',
            filled($newIp) && in_array($newIp, $ips, true) => 'new',
            filled($oldIp) && in_array($oldIp, $ips, true) => 'old',
            collect($ips)->contains(fn (string $ip) => Cloudflare::owns($ip)) => 'cloudflare',
            default => 'proxy',
        };
    }

    /** Send the request to $ip whatever DNS says, or to wherever DNS says when $ip is null. */
    private function fetch(?string $ip, string $url): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;

        return Http::withOptions([
            'curl' => $ip === null ? [] : [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
            'verify' => false,
            'allow_redirects' => false,
        ])
            ->withHeaders(['User-Agent' => 'forge-migrator'])
            ->timeout(20)
            ->connectTimeout(10)
            ->get($url);
    }

    /**
     * Current A records for a hostname.
     *
     * @return array<int, array{ip: string, ttl: int}>
     */
    public function dns(string $host): array
    {
        $records = @dns_get_record($host, DNS_A) ?: [];

        return array_values(array_map(
            fn (array $record) => ['ip' => (string) ($record['ip'] ?? ''), 'ttl' => (int) ($record['ttl'] ?? 0)],
            array_filter($records, fn (array $record) => isset($record['ip'])),
        ));
    }
}

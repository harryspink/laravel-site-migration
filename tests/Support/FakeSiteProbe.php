<?php

namespace Tests\Support;

use App\Migration\SiteProbe;
use Closure;

/**
 * SiteProbe without the network.
 *
 * By default the answer for an IP follows the state of the FakeServer at
 * that address: 503 while the site is down, 200 while it is up, no answer
 * when HTTPS is asked of a site without a certificate. A test can pin the
 * answer for an IP instead (a status, null for "unreachable", or a
 * closure), and set the A records of a hostname.
 */
class FakeSiteProbe extends SiteProbe
{
    /** @var array<string, int|Closure|null> pinned answers by IP */
    public array $answers = [];

    /** @var array<string, array<int, array{ip: string, ttl: int}>> A records by hostname */
    public array $records = [];

    /** @var array<int, array{seq: int, ip: string, host: string, path: string, https: bool, status: ?int}> */
    public array $calls = [];

    /** @var array<string, string> for a name behind a proxy: the server IP the proxy passes requests on to */
    public array $origins = [];

    /** @var array<string, int> names whose proxy refuses the tool's requests, with the status it answers */
    public array $refusals = [];

    /** @var array<int, array{url: string, status: ?int}> requests made the way a visitor would */
    public array $publicCalls = [];

    public function __construct(
        private readonly FakeServers $servers,
        private readonly Timeline $timeline,
    ) {}

    /** Pin what requests to $ip answer from now on. */
    public function answer(string $ip, int|Closure|null $status): void
    {
        $this->answers[$ip] = $status;
    }

    /** Go back to following the server's state. */
    public function follow(string $ip): void
    {
        unset($this->answers[$ip]);
    }

    /** @param  array<int, string>  $ips */
    public function pointDnsAt(string $host, array $ips, int $ttl = 300): void
    {
        $this->records[$host] = array_map(fn (string $ip) => ['ip' => $ip, 'ttl' => $ttl], $ips);
    }

    public function status(string $ip, string $host, string $path = '/', bool $https = false): ?int
    {
        if (array_key_exists($ip, $this->answers)) {
            $status = $this->answers[$ip] instanceof Closure ? ($this->answers[$ip])($host, $path, $https) : $this->answers[$ip];
        } else {
            $status = $this->fromServer($ip, $host, $https);
        }

        $seq = $this->timeline->add('probe', ['ip' => $ip, 'host' => $host, 'path' => $path, 'https' => $https, 'status' => $status]);
        $this->calls[] = ['seq' => $seq, 'ip' => $ip, 'host' => $host, 'path' => $path, 'https' => $https, 'status' => $status];

        return $status;
    }

    public function dns(string $host): array
    {
        return $this->records[$host] ?? [];
    }

    /** Put a name behind a proxy at $addresses that passes requests on to the server at $origin. */
    public function putBehindProxy(string $host, array $addresses, string $origin): void
    {
        $this->pointDnsAt($host, $addresses);
        $this->origins[$host] = $origin;
    }

    public function publicGet(string $url): ?array
    {
        $answer = $this->publicAnswer(
            (string) parse_url($url, PHP_URL_HOST),
            (string) (parse_url($url, PHP_URL_PATH) ?: '/'),
            parse_url($url, PHP_URL_SCHEME) === 'https',
        );

        $this->timeline->add('public', ['url' => $url, 'status' => $answer['status'] ?? null]);
        $this->publicCalls[] = ['url' => $url, 'status' => $answer['status'] ?? null];

        return $answer;
    }

    /** @return array{status: int, body: string}|null */
    private function publicAnswer(string $host, string $path, bool $https): ?array
    {
        if (isset($this->refusals[$host])) {
            return ['status' => $this->refusals[$host], 'body' => 'Access denied'];
        }

        $addresses = array_column($this->records[$host] ?? [], 'ip');

        if ($addresses === []) {
            return null;
        }

        // A proxy answers for the name itself (with its own certificate) and fetches from its origin.
        $proxied = isset($this->origins[$host]);
        $server = $this->servers->servers[$proxied ? $this->origins[$host] : $addresses[0]] ?? null;
        $site = $server?->serving($host);

        return match (true) {
            ! $server, $https && ! $proxied && ! $site?->tls => null,
            ! $site, ! $site->installed => ['status' => 404, 'body' => ''],
            // Nginx serves a file that exists without asking the application, maintenance mode or not.
            isset($site->published['public'.$path]) => ['status' => 200, 'body' => $site->published['public'.$path]],
            $site->down => ['status' => 503, 'body' => 'Service Unavailable'],
            default => ['status' => 404, 'body' => 'Not Found'],
        };
    }

    private function fromServer(string $ip, string $host, bool $https): ?int
    {
        $site = ($this->servers->servers[$ip] ?? null)?->site($host);

        return match (true) {
            // Nothing listens there, or Nginx has no certificate to offer for this name.
            ! isset($this->servers->servers[$ip]), $https && ! $site?->tls => null,
            // Nginx's catch-all for a name it does not serve, or a site without code.
            ! $site, ! $site->installed => 404,
            // (A site with a certificate sends plain HTTP to HTTPS on the same name; the
            // real probe follows that, so the answer is the application's either way.)
            $site->down => 503,
            default => 200,
        };
    }
}

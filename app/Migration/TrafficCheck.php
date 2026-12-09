<?php

namespace App\Migration;

use App\Ssh\RemoteApp;
use App\Ssh\SshException;
use Illuminate\Support\Str;

/**
 * Finds out which server the public is sent to for a name.
 *
 * DNS cannot answer that for a site behind Cloudflare, another proxy, a CDN
 * or a load balancer: the name resolves to their addresses whichever server
 * they pass requests on to. So the question is asked directly. A file with
 * a random name is placed in the new site's web directory, requested
 * through the public name, and removed again. Only the new server has it,
 * so getting it back proves the request ended up there.
 */
class TrafficCheck
{
    /** Answers that come from something in front refusing the request, not from either server. */
    private const REFUSED = [401, 403, 429];

    public function __construct(private readonly SiteProbe $probe) {}

    /**
     * @param  array<int, string>  $hosts
     * @return array<string, array{reaches: ?bool, status: ?int, error?: string}> by hostname;
     *                                                                            "reaches" is null when it could not be told
     */
    public function reaching(RemoteApp $newSite, array $hosts): array
    {
        $hosts = array_values(array_unique($hosts));

        if ($hosts === []) {
            return [];
        }

        $token = Str::lower(Str::random(40));
        $path = '.well-known/forge-migrator/'.$token.'.txt';

        try {
            $newSite->publish($path, $token);
        } catch (SshException $e) {
            return array_fill_keys($hosts, [
                'reaches' => null,
                'status' => null,
                'error' => 'the test file could not be placed on the new server ('.Str::limit($e->getMessage(), 200).')',
            ]);
        }

        try {
            $results = [];

            foreach ($hosts as $host) {
                $results[$host] = $this->ask($host, '/'.$path, $token);
            }

            return $results;
        } finally {
            $newSite->unpublish($path);
        }
    }

    /** @return array{reaches: ?bool, status: ?int} */
    private function ask(string $host, string $path, string $token): array
    {
        $answer = null;

        // Plain HTTP first: that is the request Let's Encrypt makes too.
        foreach (['http', 'https'] as $scheme) {
            $response = $this->probe->publicGet($scheme.'://'.$host.$path);

            if ($response !== null && trim($response['body']) === $token) {
                return ['reaches' => true, 'status' => $response['status']];
            }

            $answer ??= $response;
        }

        $status = $answer['status'] ?? null;

        return ['reaches' => $status === null || in_array($status, self::REFUSED, true) ? null : false, 'status' => $status];
    }

    /**
     * One result in words, to follow "a request for it".
     *
     * @param  array{reaches: ?bool, status: ?int, error?: string}  $result
     */
    public static function describe(array $result): string
    {
        $status = $result['status'] ?? null;

        return match (true) {
            isset($result['error']) => 'could not be made: '.$result['error'],
            $result['reaches'] === true => 'reached the new server',
            $status === null => 'got no answer',
            $status === 503 => 'answered 503, which is the old server\'s maintenance page',
            in_array($status, self::REFUSED, true) => "was refused with {$status} before it reached either server, so this could not be checked",
            default => "answered {$status}, not from the new server",
        };
    }
}

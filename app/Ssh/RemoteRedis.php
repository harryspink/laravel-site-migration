<?php

namespace App\Ssh;

use Illuminate\Support\Str;

/**
 * Removes one application's keys from a Redis that other sites may share.
 *
 * `php artisan cache:clear` runs FLUSHDB, which would empty every site's
 * cache in that Redis database. This deletes by key prefix instead.
 */
class RemoteRedis
{
    /**
     * @param  array<int, array{database: int, prefix: string}>  $targets
     * @param  array{host?: ?string, port?: int|string|null, password?: ?string}  $connection
     * @return int number of keys removed
     */
    public function purge(SshConnection $ssh, array $targets, array $connection = []): int
    {
        $host = $connection['host'] ?? '127.0.0.1';
        $host = in_array($host, [null, '', 'localhost'], true) ? '127.0.0.1' : $host;
        $port = (int) ($connection['port'] ?? 6379) ?: 6379;
        $password = $connection['password'] ?? null;

        $lines = ['removed=0'];

        if (filled($password) && $password !== 'null') {
            $marker = 'FM_RD_'.Str::upper(Str::random(12));
            $lines[] = "REDISCLI_AUTH=\$(cat <<'{$marker}'\n{$password}\n{$marker}\n)";
            $lines[] = 'export REDISCLI_AUTH';
        }

        foreach ($targets as $target) {
            $prefix = (string) $target['prefix'];

            // An empty prefix would match every key in the database.
            if ($prefix === '') {
                continue;
            }

            $cli = sprintf('redis-cli -h %s -p %d -n %d', escapeshellarg($host), $port, (int) $target['database']);
            $pattern = escapeshellarg(self::escapeGlob($prefix).'*');

            $lines[] = "count=\$({$cli} --scan --pattern {$pattern} | wc -l)";
            $lines[] = "{$cli} --scan --pattern {$pattern} | xargs -r -d '\\n' -n 500 {$cli} unlink > /dev/null";
            $lines[] = 'removed=$((removed + count))';
        }

        $lines[] = 'echo "FM_REMOVED:$removed"';

        $result = $ssh->run(implode("\n", $lines), 300);

        return (int) Str::after($result->trimmed(), 'FM_REMOVED:');
    }

    /**
     * Hosts of the application's Redis connections that are not the server
     * itself. The .env is copied as it is, so such a Redis is used by the old
     * and the new site alike: it must not be purged, and the two sites share
     * cache, sessions and queues in it.
     *
     * @param  array<string, mixed>  $app  RemoteApp::inspect() output
     * @return array<int, string>
     */
    public static function remoteHosts(array $app): array
    {
        return collect($app['redis']['connections'] ?? [])->pluck('host')
            ->reject(fn ($host) => in_array($host, [null, '', 'localhost', '127.0.0.1', '::1'], true))
            ->map(fn ($host) => (string) $host)
            ->unique()->values()->all();
    }

    /** Escape glob characters so a prefix is matched literally by SCAN. */
    public static function escapeGlob(string $value): string
    {
        return preg_replace('/([\\\\*?\[\]])/', '\\\\$1', $value);
    }
}

<?php

namespace App\Migration;

/**
 * Works out which queues a site consumes, and with what worker settings,
 * from the application's own configuration (see RemoteApp::inspect()) and
 * from the queue-worker processes Forge runs for it.
 */
class QueueTargets
{
    /**
     * @param  array<string, mixed>  $app  RemoteApp::inspect() output
     * @param  array<int, array<string, mixed>>  $processes  Forge background processes of the site
     * @return array<int, array{connection: string, queue: array<int, string>, driver: ?string, timeout: int, tries: int, memory: int}>
     */
    public static function from(array $app, array $processes = []): array
    {
        $default = (string) ($app['queue']['default'] ?? 'sync');
        $targets = [];

        foreach ($app['horizon']['supervisors'] ?? [] as $supervisor) {
            self::add($targets, (string) $supervisor['connection'], (array) $supervisor['queue'], [
                'timeout' => (int) ($supervisor['timeout'] ?? 60),
                'tries' => (int) ($supervisor['tries'] ?? 1),
                'memory' => (int) ($supervisor['memory'] ?? 128),
            ]);
        }

        foreach ($processes as $process) {
            $command = (string) ($process['command'] ?? '');

            if (! preg_match('/artisan\s+queue:(work|listen)(?:\s+([^\s-][^\s]*))?/', $command, $m)) {
                continue;
            }

            self::add($targets, $m[2] ?? $default, self::option($command, 'queue') ? explode(',', self::option($command, 'queue')) : [], [
                'timeout' => (int) (self::option($command, 'timeout') ?? 60),
                'tries' => (int) (self::option($command, 'tries') ?? 1),
                'memory' => (int) (self::option($command, 'memory') ?? 128),
            ]);
        }

        // The default connection's own queue, in case nothing above covers it.
        if ($targets === [] && ! in_array($app['queue']['driver'] ?? 'sync', ['sync', 'null', null], true)) {
            self::add($targets, $default, [(string) ($app['queue']['queue'] ?? 'default')], ['timeout' => 60, 'tries' => 1, 'memory' => 128]);
        }

        foreach ($targets as $connection => $target) {
            $targets[$connection]['queue'] = $target['queue'] ?: [(string) ($app['queue']['queue'] ?? 'default')];
            $targets[$connection]['driver'] = $connection === $default
                ? ($app['queue']['driver'] ?? null)
                : (isset($app['redis']['connections'][$connection]) || $connection === 'redis' ? 'redis' : null);
        }

        return array_values($targets);
    }

    /** @param  array<string, array<string, mixed>>  $targets */
    private static function add(array &$targets, string $connection, array $queues, array $options): void
    {
        $existing = $targets[$connection] ?? ['connection' => $connection, 'queue' => [], 'timeout' => 0, 'tries' => 0, 'memory' => 0];

        $targets[$connection] = [
            'connection' => $connection,
            'queue' => array_values(array_unique([...$existing['queue'], ...array_filter(array_map('trim', $queues))])),
            // Be at least as patient as the most patient worker for this connection.
            'timeout' => max($existing['timeout'], $options['timeout']),
            'tries' => max($existing['tries'], $options['tries']),
            'memory' => max($existing['memory'], $options['memory']),
        ];
    }

    private static function option(string $command, string $name): ?string
    {
        return preg_match('/--'.preg_quote($name, '/').'[= ]([^\s]+)/', $command, $m) ? trim($m[1], '"\'') : null;
    }
}

<?php

namespace App\Ssh;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * A Laravel application on a server, driven as the site's own unix user.
 *
 * Everything here runs in the site's directory with the site's PHP binary.
 * Running as the site user matters: files created by anyone else under
 * storage/ would break the site.
 */
class RemoteApp
{
    private const JSON_MARKER = 'FM_JSON:';

    /** Long-running processes that are not "work in progress". */
    private const DAEMON_PATTERN = '/artisan\s+(horizon(:supervisor|:work)?|queue:(work|listen)|octane:\S+|reverb:start|pulse:(check|work)|inertia:start-ssr|schedule:work)\b/';

    public function __construct(
        private readonly SshConnection $ssh,
        private readonly SitePaths $paths,
    ) {}

    public function paths(): SitePaths
    {
        return $this->paths;
    }

    public function connection(): SshConnection
    {
        return $this->ssh;
    }

    /** Is there an installed application here (code and its dependencies)? */
    public function exists(): bool
    {
        return $this->ssh->tryRun(
            'test -f '.escapeshellarg($this->paths->app.'/artisan').' && test -f '.escapeshellarg($this->paths->app.'/vendor/autoload.php')
        )->successful();
    }

    /** Run `php artisan …` in the site directory. */
    public function artisan(string $command, ?int $timeout = null): SshResult
    {
        return $this->ssh->run($this->inApp($this->paths->php.' artisan '.$command.' 2>&1'), $timeout);
    }

    public function tryArtisan(string $command, ?int $timeout = null): SshResult
    {
        return $this->ssh->tryRun($this->inApp($this->paths->php.' artisan '.$command.' 2>&1'), $timeout);
    }

    public function currentCommit(): ?string
    {
        $result = $this->ssh->tryRun($this->inApp('git rev-parse HEAD 2>/dev/null'));

        return $result->successful() && preg_match('/^[0-9a-f]{40}$/', $result->trimmed()) ? $result->trimmed() : null;
    }

    /**
     * Read the application's own configuration: Redis prefix and database
     * numbers, cache / session / queue drivers and Horizon supervisors.
     * Read-only: it boots the framework and prints config values.
     *
     * @return array<string, mixed>
     */
    public function inspect(): array
    {
        $result = $this->php(<<<'PHP'
        $env = $app->environment();
        $redis = (array) config('database.redis', []);
        $connections = [];
        foreach ($redis as $name => $connection) {
            if (is_array($connection) && (isset($connection['host']) || isset($connection['url']))) {
                $connections[$name] = [
                    'host' => $connection['host'] ?? null,
                    'port' => $connection['port'] ?? null,
                    'database' => (int) ($connection['database'] ?? 0),
                    'has_password' => ! empty($connection['password']),
                ];
            }
        }

        $supervisors = [];
        if (is_array(config('horizon'))) {
            $environments = (array) config('horizon.environments', []);
            $plan = array_replace_recursive($environments['*'] ?? [], $environments[$env] ?? []);
            foreach ($plan as $name => $options) {
                $options = array_replace_recursive((array) (config('horizon.defaults')[$name] ?? []), (array) $options);
                $supervisors[$name] = [
                    'connection' => $options['connection'] ?? config('queue.default'),
                    'queue' => array_values((array) ($options['queue'] ?? ['default'])),
                    'timeout' => (int) ($options['timeout'] ?? 60),
                    'tries' => (int) ($options['tries'] ?? ($options['maxTries'] ?? 1)),
                    'backoff' => $options['backoff'] ?? 0,
                    'memory' => (int) ($options['memory'] ?? 128),
                    'force' => (bool) ($options['force'] ?? false),
                ];
            }
        }

        $cacheStore = config('cache.default');
        $queue = config('queue.default');

        $data = [
            'laravel' => $app->version(),
            'environment' => $env,
            'name' => config('app.name'),
            'down' => $app->isDownForMaintenance(),
            'maintenance_driver' => config('app.maintenance.driver'),
            'redis' => [
                'client' => $redis['client'] ?? null,
                'prefix' => (string) ($redis['options']['prefix'] ?? ''),
                'connections' => $connections,
            ],
            'cache' => [
                'store' => $cacheStore,
                'driver' => config("cache.stores.$cacheStore.driver"),
                'connection' => config("cache.stores.$cacheStore.connection"),
                'prefix' => config('cache.prefix'),
            ],
            'session' => ['driver' => config('session.driver'), 'connection' => config('session.connection')],
            'queue' => [
                'default' => $queue,
                'driver' => config("queue.connections.$queue.driver"),
                'connection' => config("queue.connections.$queue.connection"),
                'queue' => config("queue.connections.$queue.queue", 'default'),
            ],
            'horizon' => ['installed' => is_array(config('horizon')), 'prefix' => config('horizon.prefix'), 'supervisors' => $supervisors],
            'octane' => ['server' => config('octane.server')],
        ];
        PHP);

        return $result;
    }

    /**
     * Ready, delayed and reserved job counts for each queue.
     *
     * @param  array<int, array{connection: string, queue: array<int, string>}>  $targets
     * @return array<int, array{connection: string, queue: string, driver: string, ready: int, delayed: int, reserved: int}>
     */
    public function queueSizes(array $targets): array
    {
        $encoded = base64_encode(json_encode(array_values($targets)));

        $result = $this->php(<<<PHP
        \$targets = json_decode(base64_decode('{$encoded}'), true);
        \$data = [];
        foreach (\$targets as \$target) {
            \$driver = config('queue.connections.'.\$target['connection'].'.driver');
            \$connection = \\Illuminate\\Support\\Facades\\Queue::connection(\$target['connection']);
            foreach (\$target['queue'] as \$queue) {
                \$row = ['connection' => \$target['connection'], 'queue' => \$queue, 'driver' => \$driver, 'ready' => 0, 'delayed' => 0, 'reserved' => 0];
                if (\$driver === 'redis') {
                    \$name = \$connection->getQueue(\$queue);
                    \$redis = \$connection->getConnection();
                    \$row['ready'] = (int) \$redis->llen(\$name);
                    \$row['delayed'] = (int) \$redis->zcard(\$name.':delayed');
                    \$row['reserved'] = (int) \$redis->zcard(\$name.':reserved');
                } else {
                    \$row['ready'] = (int) \$connection->size(\$queue);
                }
                \$data[] = \$row;
            }
        }
        PHP);

        return array_values($result);
    }

    /**
     * Artisan commands currently running in the site directory, other than
     * long-lived daemons (Horizon, workers, Octane, Reverb…).
     *
     * @return array<int, string>
     */
    public function runningCommands(): array
    {
        $root = escapeshellarg($this->paths->root);

        $result = $this->ssh->run(<<<BASH
        root={$root}
        for p in /proc/[0-9]*; do
            cwd=\$(readlink "\$p/cwd" 2>/dev/null) || continue
            case "\$cwd" in
                "\$root"|"\$root"/*)
                    cmd=\$(tr '\\0\\n' '  ' < "\$p/cmdline" 2>/dev/null) || continue
                    [ -n "\$cmd" ] && echo "\$cmd"
                    ;;
            esac
        done
        true
        BASH);

        return array_values(array_filter(
            $result->lines(),
            fn (string $command) => str_contains($command, 'artisan') && ! preg_match(self::DAEMON_PATTERN, $command),
        ));
    }

    /**
     * Can the application reach its database and Redis, and are any
     * migrations waiting to run?
     *
     * @return array{database: bool, redis: ?bool, pending_migrations: int, down: bool, errors: array<int, string>}
     */
    public function health(): array
    {
        return $this->php(<<<'PHP'
        $data = ['database' => false, 'redis' => null, 'pending_migrations' => 0, 'down' => $app->isDownForMaintenance(), 'errors' => []];
        try {
            \Illuminate\Support\Facades\DB::select('select 1');
            $data['database'] = true;
            $migrator = $app->make('migrator');
            if ($migrator->repositoryExists()) {
                $ran = $migrator->getRepository()->getRan();
                $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));
                $data['pending_migrations'] = count(array_diff(array_keys($files), $ran));
            }
        } catch (\Throwable $e) {
            $data['errors'][] = 'database: '.$e->getMessage();
        }
        $usesRedis = in_array('redis', [
            config('cache.stores.'.config('cache.default').'.driver'),
            config('queue.connections.'.config('queue.default').'.driver'),
            config('session.driver'),
        ], true);
        if ($usesRedis) {
            try {
                \Illuminate\Support\Facades\Redis::connection()->ping();
                $data['redis'] = true;
            } catch (\Throwable $e) {
                $data['redis'] = false;
                $data['errors'][] = 'redis: '.$e->getMessage();
            }
        }
        PHP);
    }

    /**
     * Files in the site directory that git does not track and that a fresh
     * clone would therefore not have (Passport keys, service-account files…).
     * Dependencies, build output, caches, logs and sessions are left out.
     *
     * @param  array<int, string>  $shared  paths shared between the releases of a zero-downtime site, such as "storage"
     * @return array<int, string>
     */
    public function untrackedFiles(array $shared = [], int $limit = 200): array
    {
        $result = $this->ssh->tryRun($this->inApp(self::untrackedScript($shared)), 120);

        return self::worthCopying($result->lines(), $limit);
    }

    /**
     * Lists, relative to the application directory, what git does not track.
     *
     * In a zero-downtime site a shared path is a symlink out of the release.
     * git reports the link itself and nothing behind it, so links are left
     * out and the shared paths are searched separately.
     *
     * @param  array<int, string>  $shared
     */
    public static function untrackedScript(array $shared = []): string
    {
        $lines = [
            '{ git ls-files --others --exclude-standard --ignored 2>/dev/null || true; git ls-files --others --exclude-standard 2>/dev/null || true; } \\',
            "    | { grep -vE '^(vendor|node_modules)/' || true; } \\",
            '    | while IFS= read -r f; do [ -L "$f" ] || printf \'%s\\n\' "$f"; done',
        ];

        $shared = array_values(array_filter(array_map(fn ($path) => trim((string) $path, '/'), $shared)));

        if ($shared !== []) {
            $skip = "\\( -path '*/storage/framework' -o -path '*/storage/logs' -o -path '*/storage/debugbar' -o -path '*/storage/pail' -o -path '*/storage/clockwork' -o -name node_modules -o -name vendor -o -name .git \\)";

            array_push(
                $lines,
                'for d in '.implode(' ', array_map('escapeshellarg', $shared)).'; do',
                '    if [ -d "./$d" ]; then',
                "        find -L \"./\$d\" {$skip} -prune -o -type f -print 2>/dev/null | sed -n '1,5000{s#^\\./##;p}' || true",
                '    elif [ -f "./$d" ]; then',
                '        printf \'%s\\n\' "$d"',
                '    fi',
                'done',
            );
        }

        $lines[] = 'true';

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, string>  $files
     * @return array<int, string>
     */
    public static function worthCopying(array $files, int $limit = 200): array
    {
        $ignore = '#^(vendor/|node_modules/|public/(build|hot|storage|vendor)|bootstrap/cache/|storage/(logs|framework|debugbar|pail|clockwork)/|\.env$|\.git/|.*\.log$|\.phpunit|storage/(.*/)?\.gitignore$)#';

        return collect($files)
            ->unique()
            ->reject(fn (string $file) => preg_match($ignore, $file))
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * Put a small file where the web server serves it. $path is relative to
     * the site's web directory: "x/y.txt" is then served as /x/y.txt.
     */
    public function publish(string $path, string $content): void
    {
        [$directory, $file] = $this->served($path);

        $this->ssh->run($this->inApp(
            'mkdir -p -- '.escapeshellarg($directory)."
printf '%s' ".escapeshellarg($content).' > '.escapeshellarg($file)
        ));
    }

    /** Take a published file away again, and its directory if that is left empty. */
    public function unpublish(string $path): void
    {
        [$directory, $file] = $this->served($path);

        $this->ssh->tryRun($this->inApp(
            'rm -f -- '.escapeshellarg($file).'
rmdir -- '.escapeshellarg($directory).' 2>/dev/null || true'
        ));
    }

    /** @return array{0: string, 1: string} directory and file, relative to the application */
    private function served(string $path): array
    {
        $file = ltrim(trim($this->paths->webDirectory, '/').'/'.ltrim($path, '/'), '/');

        return [dirname($file), $file];
    }

    /**
     * Boot the application and run $body, which must fill $data; returns it.
     *
     * @return array<string|int, mixed>
     */
    private function php(string $body): array
    {
        $marker = 'FM_PHP_'.Str::upper(Str::random(12));
        $jsonMarker = self::JSON_MARKER;

        $script = <<<PHP
        <?php
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        require 'vendor/autoload.php';
        \$app = require 'bootstrap/app.php';
        \$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        \$data = [];
        {$body}
        echo "\\n{$jsonMarker}".json_encode(\$data)."\\n";
        PHP;

        // Heredocs above are indented for readability; PHP does not mind.
        $result = $this->ssh->run(
            $this->inApp($this->paths->php." <<'{$marker}'\n{$script}\n{$marker}"),
            180,
        );

        $data = $result->jsonAfter(self::JSON_MARKER);

        if ($data === null) {
            throw new RuntimeException(
                "Could not read the application on {$this->ssh->label()}: ".Str::limit(trim($result->output.' '.$result->errorOutput), 500)
            );
        }

        return $data;
    }

    private function inApp(string $command): string
    {
        return 'cd '.escapeshellarg($this->paths->app)."\n".$command;
    }
}

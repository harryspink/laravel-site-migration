<?php

namespace Tests\Support;

use Illuminate\Support\Str;
use LogicException;

/** A Laravel application in a site directory on a FakeServer. */
class FakeSite
{
    /** `php artisan down` was run (by Forge's maintenance integration). */
    public bool $down = false;

    /** Nginx has a certificate for this site. */
    public bool $tls = false;

    /** The commit checked out, as `git rev-parse HEAD` reports it. */
    public ?string $commit = null;

    /** @var array<int, string> long-lived artisan processes, as /proc shows them */
    public array $daemons = [];

    /** @var array<int, string> other command lines currently running in the site directory */
    public array $running = [];

    /** @var array<int, string> files git does not track */
    public array $untracked = [];

    /** @var array<string, string> small files placed where the web server serves them: path in the application => content */
    public array $published = [];

    /** @var array<int, string> other names Nginx serves this site under */
    public array $aliases = [];

    public int $pendingMigrations = 0;

    /** @var array<string, array<string, array{ready: int, delayed: int, reserved: int}>> connection => queue => sizes */
    public array $queues = [];

    /** Whether a one-off `queue:work --stop-when-empty` gets through the ready jobs. */
    public bool $drains = true;

    /** @var array<int, string> every artisan command run here over SSH */
    public array $artisan = [];

    public function __construct(
        public readonly FakeServer $server,
        public readonly string $name,
        public readonly string $user,
        public readonly bool $zeroDowntime,
        public readonly string $php,
        public bool $installed,
        public string $env,
    ) {}

    public function root(): string
    {
        return '/home/'.$this->user.'/'.$this->name;
    }

    public function appPath(): string
    {
        return $this->root().($this->zeroDowntime ? '/current' : '');
    }

    public function hasDirectory(string $path): bool
    {
        // current/ only exists once a release has been deployed.
        return $path === $this->root() || $this->installed;
    }

    // ----- what Forge does to a site --------------------------------------

    public function setDown(bool $down): void
    {
        $this->down = $down;
    }

    public function alsoServes(string $name): void
    {
        $this->aliases[] = $name;
    }

    public function setTls(bool $tls): void
    {
        $this->tls = $tls;
    }

    public function writeEnv(string $env): void
    {
        $this->env = $env;
    }

    /** A successful deployment: code at $commit, dependencies installed, migrations run. */
    public function deploy(string $commit): void
    {
        $this->installed = true;
        $this->commit = $commit;
        $this->pendingMigrations = 0;
    }

    // ----- what the tool asks over SSH -----------------------------------

    /** @return array{0: int, 1: string} exit code and output */
    public function artisan(string $arguments): array
    {
        $this->artisan[] = $arguments;

        if ($arguments === 'up') {
            $wasDown = $this->down;
            $this->down = false;

            return [0, $wasDown ? "\n   INFO  Application is now live.\n\n" : "\n   INFO  Application is already up.\n\n"];
        }

        if ($arguments === 'migrate --force --no-interaction') {
            if ($error = $this->databaseError()) {
                return [1, "\n   Illuminate\\Database\\QueryException\n\n  {$error}\n"];
            }

            $pending = $this->pendingMigrations;
            $this->pendingMigrations = 0;

            return [0, $pending > 0 ? "\n   INFO  Running migrations.\n\n  {$pending} migration(s) ran.\n\n" : "\n   INFO  Nothing to migrate.\n\n"];
        }

        if ($arguments === 'octane:reload') {
            return [0, "\n   INFO  Reloading workers.\n\n"];
        }

        if (preg_match("/^queue:work ('[^']+') --queue=('[^']+') --force --stop-when-empty --timeout=\d+ --tries=\d+ --memory=\d+ --max-time=\d+ --no-interaction$/", $arguments, $m)) {
            $connection = FakeServer::unquote($m[1]);
            $output = '';

            foreach (explode(',', FakeServer::unquote($m[2])) as $queue) {
                $ready = $this->queues[$connection][$queue]['ready'] ?? 0;

                if ($this->drains && $ready > 0) {
                    $this->queues[$connection][$queue]['ready'] = 0;
                    $output .= str_repeat("  2026-12-06 12:00:00 App\\Jobs\\SendEmail ...... DONE\n", $ready);
                }
            }

            return [0, $output];
        }

        throw new LogicException("FakeSite {$this->name}: unexpected artisan command: {$arguments}");
    }

    /** What RemoteApp::inspect() reads from the application's configuration. */
    public function inspect(): array
    {
        $env = $this->envValues();
        $slug = Str::slug($env['APP_NAME'] ?? 'Laravel', '_');
        $redis = fn (int $database) => [
            'host' => $env['REDIS_HOST'] ?? '127.0.0.1',
            'port' => $env['REDIS_PORT'] ?? '6379',
            'database' => $database,
            'has_password' => ! in_array($env['REDIS_PASSWORD'] ?? null, [null, '', 'null'], true),
        ];
        $queue = $env['QUEUE_CONNECTION'] ?? 'database';
        $cache = $env['CACHE_STORE'] ?? 'database';

        return [
            'laravel' => '12.40.2',
            'environment' => $env['APP_ENV'] ?? 'production',
            'name' => $env['APP_NAME'] ?? 'Laravel',
            'down' => $this->down,
            'maintenance_driver' => 'file',
            'redis' => [
                'client' => $env['REDIS_CLIENT'] ?? 'phpredis',
                'prefix' => $slug.'_database_',
                'connections' => ['default' => $redis(0), 'cache' => $redis(1)],
            ],
            'cache' => ['store' => $cache, 'driver' => $cache, 'connection' => $cache === 'redis' ? 'cache' : null, 'prefix' => $slug.'_cache_'],
            'session' => ['driver' => $env['SESSION_DRIVER'] ?? 'database', 'connection' => null],
            'queue' => ['default' => $queue, 'driver' => $queue, 'connection' => $queue === 'redis' ? 'default' : null, 'queue' => 'default'],
            'horizon' => [
                'installed' => true,
                'prefix' => $slug.'_horizon:',
                'supervisors' => [
                    'supervisor-1' => ['connection' => 'redis', 'queue' => ['default'], 'timeout' => 60, 'tries' => 1, 'backoff' => 0, 'memory' => 128, 'force' => false],
                ],
            ],
            'octane' => ['server' => null],
        ];
    }

    /** What RemoteApp::health() finds. */
    public function health(): array
    {
        $env = $this->envValues();
        $error = $this->databaseError();
        $usesRedis = in_array('redis', [$env['CACHE_STORE'] ?? null, $env['QUEUE_CONNECTION'] ?? null, $env['SESSION_DRIVER'] ?? null], true);

        return [
            'database' => $error === null,
            'redis' => $usesRedis ? true : null,
            'pending_migrations' => $error === null ? $this->pendingMigrations : 0,
            'down' => $this->down,
            'errors' => $error === null ? [] : ['database: '.$error],
        ];
    }

    /**
     * What RemoteApp::queueSizes() finds.
     *
     * @param  array<int, array{connection: string, queue: array<int, string>}>  $targets
     */
    public function queueSizes(array $targets): array
    {
        $rows = [];

        foreach ($targets as $target) {
            foreach ($target['queue'] as $queue) {
                $rows[] = [
                    'connection' => $target['connection'],
                    'queue' => $queue,
                    'driver' => $target['connection'] === 'redis' ? 'redis' : 'database',
                    ...($this->queues[$target['connection']][$queue] ?? ['ready' => 0, 'delayed' => 0, 'reserved' => 0]),
                ];
            }
        }

        return $rows;
    }

    /** Why the application cannot use its database with the .env it has, or null. */
    public function databaseError(): ?string
    {
        $env = $this->envValues();
        $host = $env['DB_HOST'] ?? '127.0.0.1';
        $user = $env['DB_USERNAME'] ?? '';
        $database = $env['DB_DATABASE'] ?? '';
        $account = $this->server->mysqlUsers[$user] ?? null;

        if (! in_array($host, ['127.0.0.1', 'localhost'], true)) {
            return "SQLSTATE[HY000] [2002] Connection refused (host {$host})";
        }

        if (! $account || $account['password'] !== ($env['DB_PASSWORD'] ?? '')) {
            return "SQLSTATE[HY000] [1045] Access denied for user '{$user}'@'localhost'";
        }

        if (! isset($this->server->databases[$database])) {
            return "SQLSTATE[HY000] [1049] Unknown database '{$database}'";
        }

        if (! in_array('*', $account['databases'], true) && ! in_array($database, $account['databases'], true)) {
            return "SQLSTATE[HY000] [1044] Access denied for user '{$user}'@'localhost' to database '{$database}'";
        }

        return null;
    }

    /** @return array<string, string> */
    public function envValues(): array
    {
        $values = [];

        foreach (preg_split('/\R/', $this->env) as $line) {
            if (! preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $line, $m)) {
                continue;
            }

            $values[$m[1]] = match (true) {
                (bool) preg_match('/^"(.*)"$/', $m[2], $quoted) => strtr($quoted[1], ['\\"' => '"', '\\\\' => '\\', '\\$' => '$']),
                (bool) preg_match("/^'(.*)'$/", $m[2], $quoted) => $quoted[1],
                default => $m[2],
            };
        }

        return $values;
    }
}

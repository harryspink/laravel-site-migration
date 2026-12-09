<?php

namespace App\Migration;

use App\Forge\ForgeClient;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\SiteMigration;
use App\Ssh\RemoteApp;
use App\Ssh\RemoteMysql;
use App\Ssh\SitePaths;
use App\Ssh\Ssh;
use App\Ssh\SshConnection;
use RuntimeException;

/**
 * Everything a step needs: the migration and its state, Forge, SSH, and a
 * log that goes to the step being run.
 */
class MigrationContext
{
    private ?array $targetServer = null;

    public function __construct(
        public readonly SiteMigration $migration,
        public readonly MigrationRun $run,
        public readonly ForgeClient $forge,
        public readonly Ssh $ssh,
        public readonly SiteProbe $probe,
        public readonly Redactor $redactor,
        private readonly ?MigrationStep $step = null,
    ) {}

    public function log(string $message): void
    {
        $this->step?->appendLog($this->redactor->redact($message));
        $this->run->beat();
    }

    // ----- state and snapshot -----------------------------------------

    public function state(string $key, mixed $default = null): mixed
    {
        return $this->migration->stateGet($key, $default);
    }

    public function put(string $key, mixed $value): void
    {
        $this->migration->statePut($key, $value);
    }

    public function forget(string $key): void
    {
        $this->migration->stateForget($key);
    }

    public function snap(string $key, mixed $default = null): mixed
    {
        return $this->migration->snap($key, $default);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->migration->option($key, $default);
    }

    /** Did someone press "Continue anyway" on this step's last warning? */
    public function acknowledged(): bool
    {
        return $this->step !== null
            && in_array($this->step->step, (array) $this->run->option('acknowledged', []), true);
    }

    // ----- ids ---------------------------------------------------------

    public function sourceServerId(): int
    {
        return (int) $this->migration->source_server_id;
    }

    public function sourceSiteId(): int
    {
        return (int) $this->migration->source_site_id;
    }

    public function targetServerId(): int
    {
        return (int) $this->migration->target_server_id;
    }

    public function targetSiteId(): int
    {
        $id = $this->migration->target_site_id ?? $this->state('target.site_id');

        if (! $id) {
            throw new RuntimeException('The site has not been created on the target server yet.');
        }

        return (int) $id;
    }

    public function hasTargetSite(): bool
    {
        return (bool) ($this->migration->target_site_id ?? $this->state('target.site_id'));
    }

    // ----- servers and sites ------------------------------------------

    /** @return array<string, mixed> */
    public function sourceServer(): array
    {
        return (array) $this->snap('server', []);
    }

    /** @return array<string, mixed> */
    public function targetServer(): array
    {
        return $this->targetServer ??= $this->forge->server($this->targetServerId());
    }

    /** @return array<string, mixed> */
    public function sourceSite(): array
    {
        return (array) $this->snap('site', []);
    }

    /** @return array<string, mixed> */
    public function targetSite(): array
    {
        return $this->forge->site($this->targetSiteId());
    }

    public function domain(): string
    {
        return (string) $this->migration->domain;
    }

    public function sourcePaths(): SitePaths
    {
        return SitePaths::for($this->sourceSite(), $this->sourceServer()['php_version'] ?? null);
    }

    /** The new site has the same name, user and layout as the old one. */
    public function targetPaths(): SitePaths
    {
        return $this->sourcePaths();
    }

    // ----- SSH ---------------------------------------------------------

    public function sourceSsh(string $user = 'forge'): SshConnection
    {
        return $this->ssh->to($this->sourceServer(), $user);
    }

    public function targetSsh(string $user = 'forge'): SshConnection
    {
        return $this->ssh->to($this->targetServer(), $user);
    }

    public function sourceApp(): RemoteApp
    {
        $paths = $this->sourcePaths();

        return new RemoteApp($this->sourceSsh($paths->user), $paths);
    }

    public function targetApp(): RemoteApp
    {
        $paths = $this->targetPaths();

        return new RemoteApp($this->targetSsh($paths->user), $paths);
    }

    public function sourceMysql(): RemoteMysql
    {
        $database = TargetPlan::sourceDatabase((string) $this->snap('env', ''));

        return new RemoteMysql($this->sourceSsh(), $database);
    }

    public function targetMysql(): RemoteMysql
    {
        $database = $this->state('target.db');

        if (! is_array($database) || blank($database['password'] ?? null)) {
            throw new RuntimeException('The target database has not been created yet.');
        }

        return new RemoteMysql($this->targetSsh(), [
            'database' => $database['name'],
            'username' => $database['user'],
            'password' => $database['password'],
            'host' => '127.0.0.1',
            'port' => 3306,
        ]);
    }

    // ----- waiting -----------------------------------------------------

    /**
     * Poll Forge until $check returns a value.
     *
     * @template T
     *
     * @param  callable(): (T|null|false)  $check
     * @return T
     */
    public function wait(callable $check, string $timeoutKey, string $what): mixed
    {
        return $this->forge->waitUntil(function () use ($check) {
            $this->run->beat();

            return $check();
        }, (int) config('migrator.timeouts.'.$timeoutKey, 300), $what);
    }

    /** Should the source site answer over HTTPS? */
    public function sourceUsesHttps(): bool
    {
        return (bool) ($this->sourceSite()['https'] ?? false);
    }
}

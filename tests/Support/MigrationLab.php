<?php

namespace Tests\Support;

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Forge\ForgeClient;
use App\Jobs\PrepareMigration;
use App\Migration\MigrationRunner;
use App\Migration\SiteProbe;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\SiteMigration;
use App\Ssh\Ssh;
use App\Ssh\SshKey;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Everything an end-to-end pipeline test needs, wired together: the fake
 * Forge organisation, the two fake servers behind it, the fake probe, the
 * tool's SSH key, and a migration created the way the wizard creates one.
 *
 * The real MigrationRunner, steps, guards, ForgeClient and SSH classes run
 * against these; only Http, Process, SiteProbe and Sleep are faked.
 */
class MigrationLab
{
    public Timeline $timeline;

    public FakeForge $forge;

    public FakeServers $servers;

    public FakeServer $source;

    public FakeServer $target;

    public FakeSiteProbe $probe;

    public SiteMigration $migration;

    private string $directory;

    /** A Redis on neither server that both can reach, when the site was booted with "redis_host". */
    public ?FakeRedis $sharedRedis = null;

    /**
     * Variations of the source site: "redis_host" makes its .env point at a
     * Redis that is not on the server itself, "full" gives it every Forge
     * integration, "crowded" fills both servers with other people's sites,
     * and "scheduler_by_hand" runs its scheduler from a plain cron entry.
     *
     * @param  array{isolated?: bool, zero_downtime?: bool, deploy_key?: bool, redis_host?: string, full?: bool, crowded?: bool, scheduler_by_hand?: bool}  $site
     */
    public static function boot(array $site = []): self
    {
        $lab = new self;

        // The tool's keypair, known_hosts and scratch files live in a throw-away directory.
        $lab->directory = storage_path('framework/testing/migrator-'.Str::lower(Str::random(12)));
        File::ensureDirectoryExists($lab->directory.'/storage', 0700);
        file_put_contents($lab->directory.'/id_ed25519', "-----BEGIN OPENSSH PRIVATE KEY-----\nnot-a-real-key\n-----END OPENSSH PRIVATE KEY-----\n");
        file_put_contents($lab->directory.'/id_ed25519.pub', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMigratorToolKeyForTests forge-migrator\n");

        app()->useStoragePath($lab->directory.'/storage');

        config([
            'migrator.ssh.key_path' => $lab->directory.'/id_ed25519',
            'migrator.ssh.known_hosts_path' => $lab->directory.'/known_hosts',
            // Steps that fail on purpose report their exception; keep that out of the real log.
            'logging.default' => 'null',
        ]);

        foreach ([SshKey::class, Ssh::class, ForgeClient::class] as $singleton) {
            app()->forgetInstance($singleton);
        }

        $lab->timeline = new Timeline;
        $lab->forge = FakeForge::install($lab->timeline, $site);
        $lab->servers = FakeServers::install($lab->timeline);
        $lab->forge->machines = $lab->servers;

        $lab->source = $lab->servers->add(new FakeServer('old-web', FakeForge::SOURCE_IP));
        $lab->target = $lab->servers->add(new FakeServer('new-web', FakeForge::TARGET_IP));
        $lab->furnish();

        $lab->probe = new FakeSiteProbe($lab->servers, $lab->timeline);
        $lab->probe->pointDnsAt(FakeForge::DOMAIN, [FakeForge::SOURCE_IP]);
        $lab->probe->pointDnsAt(FakeForge::ALIAS, [FakeForge::SOURCE_IP]);
        app()->instance(SiteProbe::class, $lab->probe);

        $lab->migration = $lab->createMigration();

        return $lab;
    }

    /** A lab whose migration has been rehearsed successfully. */
    public static function rehearsed(array $site = []): self
    {
        $lab = self::boot($site);
        $lab->succeed(RunType::Rehearsal);

        return $lab;
    }

    /** A lab whose site has been cut over successfully. */
    public static function cutOver(array $site = []): self
    {
        $lab = self::rehearsed($site);
        $lab->succeed(RunType::Final);

        return $lab;
    }

    public function cleanUp(): void
    {
        File::deleteDirectory($this->directory);
    }

    public function publicKey(): string
    {
        return trim((string) file_get_contents($this->directory.'/id_ed25519.pub'));
    }

    /** The servers as they are before the tool has ever touched them, matching FakeForge's seed. */
    private function furnish(): void
    {
        $seeded = $this->forge->sites[FakeForge::SOURCE_SITE];

        // ---- old server -------------------------------------------------
        $this->source->mysqlUsers['forge'] = ['password' => FakeForge::SOURCE_DB_PASSWORD, 'databases' => ['*']];
        $this->source->databases[FakeForge::DATABASE] = [
            'tables' => [
                'cache' => ['rows' => 0, 'checksum' => '0'],
                'migrations' => ['rows' => 87, 'checksum' => '1402887166'],
                'order_items' => ['rows' => 131907, 'checksum' => '3310095721'],
                'orders' => ['rows' => 48211, 'checksum' => '911072645'],
                'users' => ['rows' => 1250, 'checksum' => '2840113377'],
            ],
            'views' => ['monthly_revenue'],
            'routines' => [['PROCEDURE', 'archive_orders']],
            'triggers' => ['orders_after_insert'],
            'events' => ['prune_carts'],
        ];

        $site = $this->source->installSite(
            name: $seeded['name'],
            user: $seeded['user'],
            zeroDowntime: $seeded['zero_downtime_deployments'],
            php: 'php8.4',
            installed: true,
            env: $seeded['env'],
        );
        $site->commit = $this->forge->head;
        $site->tls = true;
        $site->aliases = collect($seeded['domains'])->where('type', 'alias')->pluck('name')->values()->all();
        $site->daemons = [
            'php8.4 artisan horizon',
            'php8.4 artisan horizon:supervisor old-web-Xk2p:supervisor-1 redis --workers-name=default --balance=auto',
            'php8.4 artisan horizon:work redis --name=default --supervisor=old-web-Xk2p:supervisor-1',
            'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
        ];
        $site->queues = ['redis' => [
            'default' => ['ready' => 3, 'delayed' => 1, 'reserved' => 0],
            'emails' => ['ready' => 2, 'delayed' => 0, 'reserved' => 0],
        ]];

        // The application's keys live in whichever Redis its .env names.
        $keys = [
            0 => ['acme_shop_database_queues:default', 'acme_shop_database_queues:emails', 'acme_shop_database_queues:default:delayed'],
            1 => ['acme_shop_database_acme_shop_cache_:settings', 'acme_shop_database_acme_shop_cache_:kSRdDx0rTzGqmB2yq9HbL7oXl0CkV1nUeW3fYp8A'],
        ];

        if ($host = $site->envValues()['REDIS_HOST'] ?? null and $host !== '127.0.0.1') {
            $this->sharedRedis = new FakeRedis($keys);
            $this->source->reachableRedis[$host] = $this->sharedRedis;
            $this->target->reachableRedis[$host] = $this->sharedRedis;
            $this->source->redis = [];
        } else {
            $this->source->redis = $keys;
        }

        $app = $site->appPath();
        $this->source->supervisor[FakeForge::WORKER_PROCESS] = implode("\n", [
            '[program:daemon-'.FakeForge::WORKER_PROCESS.']',
            'directory='.$app,
            'command=php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90',
            'process_name=%(program_name)s_%(process_num)02d',
            'autostart=true',
            'autorestart=true',
            'user='.$seeded['user'],
            'numprocs=2',
            'startsecs=1',
            'stopwaitsecs=95',
            'stopsignal=TERM',
            'redirect_stderr=true',
            'stdout_logfile=/home/forge/.forge/daemon-'.FakeForge::WORKER_PROCESS.'.log',
        ])."\n";

        // ---- new server: someone else's site already lives here ------------
        $this->target->mysqlUsers['forge'] = ['password' => 'target-forge-db-password', 'databases' => ['*']];
        $this->target->mysqlUsers['other_app'] = ['password' => 'other-app-db-password', 'databases' => ['other_app']];
        $this->target->databases['other_app'] = ['tables' => ['posts' => ['rows' => 12, 'checksum' => '77120934']], 'views' => [], 'routines' => []];
        $this->target->databases[FakeForge::DATABASE.'_archive'] = ['tables' => ['orders_2019' => ['rows' => 9000, 'checksum' => '5550001']], 'views' => [], 'routines' => []];

        $other = $this->target->installSite('other.example.org', 'forge', false, 'php8.4', true, $this->forge->sites[FakeForge::OTHER_SITE]['env']);
        $other->commit = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        $other->daemons = ['php8.4 artisan queue:work'];

        $this->target->redis = [0 => ['other_database_queues:default'], 1 => ['other_database_other_cache_:menu']];
    }

    /** As the wizard does: create the draft, then read the site from Forge and run the API checks. */
    private function createMigration(): SiteMigration
    {
        $source = $this->forge->servers[FakeForge::SOURCE_SERVER];
        $target = $this->forge->servers[FakeForge::TARGET_SERVER];

        $migration = SiteMigration::create([
            'user_id' => null,
            'status' => MigrationStatus::Draft,
            'domain' => FakeForge::DOMAIN,
            'source_server_id' => $source['id'],
            'source_server_name' => $source['name'],
            'source_site_id' => FakeForge::SOURCE_SITE,
            'target_server_id' => $target['id'],
            'target_server_name' => $target['name'],
            'options' => ['source_ip' => $source['ip_address'], 'target_ip' => $target['ip_address']],
        ]);

        PrepareMigration::request($migration);

        $migration->refresh();

        if (($migration->preflight['status'] ?? null) !== 'ready') {
            throw new RuntimeException('The migration could not be prepared: '.json_encode($migration->preflight));
        }

        $blocks = collect($migration->preflight['api'] ?? [])->where('level', 'block');

        if ($blocks->isNotEmpty()) {
            throw new RuntimeException('The fixture site is blocked from migrating: '.$blocks->pluck('title')->implode('; '));
        }

        return $migration;
    }

    // ------------------------------------------------------------------
    // Running
    // ------------------------------------------------------------------

    public function runner(): MigrationRunner
    {
        return app(MigrationRunner::class);
    }

    /** Start a run. The queue is "sync", so this returns once the run has stopped. */
    public function start(RunType $type, array $options = []): MigrationRun
    {
        $run = $this->runner()->start($this->migration, $type, null, $options);

        $this->migration->refresh();

        return $run->fresh();
    }

    public function resume(MigrationRun $run, bool $acknowledge = false): MigrationRun
    {
        $this->runner()->resume($run, $acknowledge);

        $this->migration->refresh();

        return $run->fresh();
    }

    /** Start a run and insist that it succeeded. */
    public function succeed(RunType $type, array $options = []): MigrationRun
    {
        $run = $this->start($type, $options);

        $this->assertRun($run, RunStatus::Succeeded);

        return $run;
    }

    public function assertRun(MigrationRun $run, RunStatus $status): void
    {
        Assert::assertSame($status, $run->status, "The {$run->type->value} run is {$run->status->value}, expected {$status->value}.\n".$this->describe($run));
    }

    /** The steps of a run with their outcome, for failure messages. */
    public function describe(MigrationRun $run): string
    {
        return $run->steps()->get()->map(function (MigrationStep $step) {
            $line = sprintf('  %-8s %s', $step->status->value, class_basename($step->step));

            if ($step->error) {
                $line .= "\n           error: ".Str::limit($step->error, 1500);
            }

            if ($step->status->value === 'failed' || $step->status->value === 'waiting') {
                $line .= "\n           log: ".Str::limit(str_replace("\n", "\n                ", (string) $step->log), 1500);
            }

            return $line;
        })->implode("\n");
    }

    /** The step of a run for a step class (the last one, when the class appears more than once). */
    public function step(MigrationRun $run, string $class): MigrationStep
    {
        return $run->steps()->where('step', $class)->get()->last()
            ?? throw new RuntimeException('The run has no step '.class_basename($class));
    }

    // ------------------------------------------------------------------
    // Where things are
    // ------------------------------------------------------------------

    public function targetSiteId(): int
    {
        return (int) $this->migration->refresh()->target_site_id;
    }

    /** The new site as Forge has it now. */
    public function targetSite(): array
    {
        return $this->forge->sites[$this->targetSiteId()];
    }

    public function sourceSite(): array
    {
        return $this->forge->sites[FakeForge::SOURCE_SITE];
    }

    public function targetSitePath(): string
    {
        return $this->forge->sitePath(FakeForge::TARGET_SERVER, $this->targetSiteId());
    }

    public function sourceServerPath(): string
    {
        return $this->forge->serverPath(FakeForge::SOURCE_SERVER);
    }

    public function targetServerPath(): string
    {
        return $this->forge->serverPath(FakeForge::TARGET_SERVER);
    }

    public function sourceApp(): FakeSite
    {
        return $this->source->site(FakeForge::DOMAIN);
    }

    public function targetApp(): FakeSite
    {
        return $this->target->site(FakeForge::DOMAIN);
    }

    // ------------------------------------------------------------------
    // State to compare before and after
    // ------------------------------------------------------------------

    /**
     * Everything about the old site a migration could alter: what Forge
     * holds for it and what is on its server.
     *
     * @return array<string, mixed>
     */
    public function sourceState(): array
    {
        $app = $this->sourceApp();

        return [
            'forge site' => $this->forge->sites[FakeForge::SOURCE_SITE],
            'forge cron entries' => collect($this->forge->jobs)->where('server_id', FakeForge::SOURCE_SERVER)->values()->all(),
            'forge processes' => collect($this->forge->processes)->where('server_id', FakeForge::SOURCE_SERVER)->values()->all(),
            'forge sites on the server' => $this->forge->sitesOn(FakeForge::SOURCE_SERVER)->pluck('id')->all(),
            'forge databases on the server' => $this->forge->databasesOn(FakeForge::SOURCE_SERVER)->all(),
            'mysql databases' => $this->source->databases,
            'mysql users' => $this->source->mysqlUsers,
            'redis keys' => $this->source->redis,
            'supervisor' => $this->source->supervisor,
            'application' => [
                'down' => $app->down, 'tls' => $app->tls, 'commit' => $app->commit, 'env' => $app->env,
                'daemons' => $app->daemons, 'queues' => $app->queues,
            ],
        ];
    }

    /**
     * What already lived on the new server before the migration and has
     * nothing to do with it. No run may change any of this.
     *
     * @return array<string, mixed>
     */
    public function bystanders(): array
    {
        $other = $this->target->site('other.example.org');

        return [
            'forge site' => $this->forge->sites[FakeForge::OTHER_SITE] ?? null,
            'forge cron entry' => $this->forge->jobs[FakeForge::OTHER_JOB] ?? null,
            'forge process' => $this->forge->processes[FakeForge::OTHER_PROCESS] ?? null,
            'forge databases' => [$this->forge->databases[FakeForge::OTHER_DATABASE] ?? null, $this->forge->databases[FakeForge::ARCHIVE_DATABASE] ?? null],
            'forge database user' => $this->forge->databaseUsers[FakeForge::OTHER_DATABASE_USER] ?? null,
            'mysql databases' => [$this->target->databases['other_app'] ?? null, $this->target->databases[FakeForge::DATABASE.'_archive'] ?? null],
            'mysql users' => [$this->target->mysqlUsers['forge'] ?? null, $this->target->mysqlUsers['other_app'] ?? null],
            'redis keys' => array_map(fn (array $keys) => array_values(array_filter($keys, fn (string $key) => str_starts_with($key, 'other_'))), $this->target->redis),
            'application' => $other ? ['down' => $other->down, 'commit' => $other->commit, 'env' => $other->env, 'daemons' => $other->daemons] : null,
        ];
    }

    /**
     * What on the new site would process work or deploy by itself. All of
     * it is empty/false while the site is dormant.
     *
     * @return array<string, mixed>
     */
    public function targetActivity(): array
    {
        $site = $this->targetSite();

        return [
            'integrations switched on' => collect($site['integrations'])
                ->except('laravel-maintenance')
                ->filter(fn (array $integration) => $integration['enabled'])
                ->keys()->all(),
            'cron entries' => $this->forge->jobsOf($site['id'])->pluck('command')->all(),
            'background processes' => $this->forge->processesOf($site['id'])->pluck('command')->all(),
            'push to deploy' => $site['quick_deploy'],
            'deployment webhooks' => array_column($site['webhooks'], 'url'),
            'heartbeats' => array_column($site['heartbeats'], 'name'),
        ];
    }

    public const DORMANT = [
        'integrations switched on' => [],
        'cron entries' => [],
        'background processes' => [],
        'push to deploy' => false,
        'deployment webhooks' => [],
        'heartbeats' => [],
    ];

    /**
     * Requests that make the new site process work or deploy by itself:
     * the scheduler, Horizon and Pulse integrations, worker processes,
     * cron entries, push-to-deploy, deployment webhooks and heartbeats.
     */
    public function goLiveRequest(): Closure
    {
        $server = $this->targetServerPath();

        return fn (array $event) => $event['channel'] === 'forge'
            && in_array($event['method'], ['POST', 'PUT', 'PATCH'], true)
            && (
                Str::is([$server.'/sites/*/integrations/laravel-scheduler', $server.'/sites/*/integrations/horizon', $server.'/sites/*/integrations/pulse'], $event['path'])
                || Str::is($server.'/background-processes*', $event['path'])
                || Str::is($server.'/scheduled-jobs*', $event['path'])
                || Str::is($server.'/sites/*/scheduled-jobs*', $event['path'])
                || Str::is($server.'/sites/*/deployments/push-to-deploy', $event['path'])
                || Str::is($server.'/sites/*/webhooks*', $event['path'])
                || Str::is($server.'/sites/*/heartbeats*', $event['path'])
            );
    }

    /**
     * The keys whose line differs between two .env files, as
     * [key => [old line, new line]]. Fails when lines were added, removed
     * or reordered: the new file must be the old one with values replaced.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function changedEnvLines(string $old, string $new): array
    {
        $old = explode("\n", $old);
        $new = explode("\n", $new);

        Assert::assertCount(count($old), $new, 'The new .env has a different number of lines than the old one.');

        $changed = [];

        foreach ($old as $index => $line) {
            if ($line !== $new[$index]) {
                Assert::assertSame(Str::before($line, '='), Str::before($new[$index], '='), "Line {$index} of the new .env holds a different key.");
                $changed[Str::before($line, '=')] = [$line, $new[$index]];
            }
        }

        return $changed;
    }

    /** MySQL credential files the tool wrote in a home directory and did not remove. */
    public function credentialFilesLeftOn(FakeServer $server): array
    {
        return collect($server->home)
            ->flatMap(fn (array $files, string $user) => collect($files)->keys()->filter(fn (string $file) => str_starts_with($file, '.fm-'))->map(fn (string $file) => "{$user}:{$file}"))
            ->values()->all();
    }

    // ------------------------------------------------------------------
    // Timeline predicates
    // ------------------------------------------------------------------

    /** A Forge request with this method whose path matches the pattern ("*" is a wildcard). */
    public function forge(string $method, string $pattern, ?Closure $body = null): Closure
    {
        return fn (array $event) => $event['channel'] === 'forge'
            && $event['method'] === strtoupper($method)
            && Str::is($pattern, $event['path'])
            && ($body === null || $body($event['body']));
    }

    /** A script of this kind run over SSH on a server. */
    public function ssh(FakeServer $server, string $kind, ?string $containing = null): Closure
    {
        return fn (array $event) => $event['channel'] === 'ssh'
            && $event['host'] === $server->ip
            && ($event['kind'] ?? null) === $kind
            && ($containing === null || str_contains($event['script'], $containing));
    }

    public function pipeline(string $kind): Closure
    {
        return fn (array $event) => $event['channel'] === 'pipeline' && $event['kind'] === $kind;
    }

    public function probed(string $ip, ?int $status): Closure
    {
        return fn (array $event) => $event['channel'] === 'probe' && $event['ip'] === $ip && $event['status'] === $status;
    }

    /** Position of the first matching event; fails the test when there is none. */
    public function when(Closure $predicate, string $what, int $from = 0): int
    {
        $seq = $this->timeline->first($predicate, $from);

        Assert::assertNotNull($seq, "Expected to find: {$what}.");

        return $seq;
    }
}

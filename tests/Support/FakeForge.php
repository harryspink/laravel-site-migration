<?php

namespace Tests\Support;

use App\Ssh\SitePaths;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;

/**
 * An in-memory Forge organisation ("acme") behind Http::fake().
 *
 * Two servers. The source server has one Laravel site with everything a
 * migration has to carry over; the target server has one unrelated site,
 * which nothing may ever touch. Requests are routed by method and path,
 * change the state here, and are answered in the JSON:API shape of Forge
 * API v2 (the shapes follow the OpenAPI document; where it leaves room
 * for interpretation the choice is noted next to the code).
 *
 * Asynchronous work finishes immediately: the answer to a create request
 * still shows the transitional status ("installing", "queued"…), and the
 * next read shows the final one.
 *
 * Every request is kept in $requests, in order, with its body and status.
 */
class FakeForge
{
    /** How the real API names a repository's provider when it reports a site. */
    private const PROVIDER_NAMES = ['github' => 'GitHub', 'gitlab' => 'GitLab', 'bitbucket' => 'Bitbucket'];

    public const ORG = 'acme';

    public const TOKEN = 'test-token';

    public const SOURCE_SERVER = 101;

    public const TARGET_SERVER = 202;

    public const SOURCE_IP = '203.0.113.10';

    public const TARGET_IP = '203.0.113.20';

    public const DOMAIN = 'app.example.com';

    public const ALIAS = 'shop.example.net';

    public const DATABASE = 'acme_shop';

    public const SOURCE_DB_PASSWORD = 'S0urce#DB pass';

    public const STRIPE_SECRET = 'sk_live_51AcmeShopSecretKey';

    // Ids of what exists before any migration runs.
    public const SOURCE_SITE = 1001;

    public const SCHEDULER_JOB = 6001;

    public const CRON_JOB = 6002;

    public const HORIZON_PROCESS = 7001;

    public const WORKER_PROCESS = 7002;

    // Only on the "full" variant of the source site.
    public const OCTANE_PROCESS = 7003;

    public const REVERB_PROCESS = 7004;

    public const INERTIA_PROCESS = 7005;

    public const PULSE_PROCESS = 7006;

    public const HEARTBEAT = 13001;

    public const COMPOSER_PASSWORD = 'nova-licence-key-8842';

    public const NPM_TOKEN = 'fa-registry-token-5521';

    public const PRIMARY_DOMAIN = 8001;

    public const ALIAS_DOMAIN = 8002;

    public const CERTIFICATE = 9001;

    public const REDIRECT_RULE = 11001;

    public const WEBHOOK = 12001;

    // The unrelated site that already lives on the target server.
    public const OTHER_SITE = 1500;

    public const OTHER_JOB = 6050;

    public const OTHER_PROCESS = 7050;

    public const OTHER_DATABASE = 3050;

    public const ARCHIVE_DATABASE = 3051;

    public const OTHER_DATABASE_USER = 4050;

    /** How many of everything crowd() adds: more than a page of a list (30). */
    public const CROWD = 35;

    /** The commit a deployment checks out: the tip of the site's branch. */
    public string $head = '4f1c9a0e7b2d4c6f8a1b3d5e7f90a2c4e6b8d0f1';

    /** Outcomes of the next deployments, first in first out; "finished" when empty. */
    public array $deploymentOutcomes = [];

    /**
     * Whether a certificate of a site on another server may be cloned.
     * The OpenAPI document only says "the ID of the certificate to clone".
     */
    public bool $crossServerCertificateClone = true;

    /** Whether Forge switches the scheduler on by itself for a new Laravel site. */
    public bool $newSitesStartScheduler = false;

    /** @var array<int, array<string, mixed>> */
    public array $servers = [];

    /** @var array<int, array<int, array<string, mixed>>> by server id */
    public array $phpVersions = [];

    /** @var array<int, array<string, mixed>> */
    public array $sshKeys = [];

    /** @var array<int, array<string, mixed>> */
    public array $databases = [];

    /** @var array<int, array<string, mixed>> */
    public array $databaseUsers = [];

    /** @var array<int, array<string, mixed>> */
    public array $sites = [];

    /** @var array<int, array<string, mixed>> cron entries, site-level and server-level */
    public array $jobs = [];

    /** @var array<int, array<string, mixed>> background processes */
    public array $processes = [];

    /** @var array<int, array{seq: int, method: string, path: string, query: array, body: array, status: int}> */
    public array $requests = [];

    public ?FakeServers $machines = null;

    /** @var array<int, array{method: string, pattern: string, status: int, body: array, apply: bool, times: int}> */
    private array $faults = [];

    /** @var array<string, int> */
    private array $sequences = [
        'site' => 2001, 'database' => 3101, 'database_user' => 4101, 'ssh_key' => 5001, 'job' => 6101,
        'process' => 7101, 'domain' => 8101, 'certificate' => 9101, 'deployment' => 10101,
        'redirect' => 11101, 'webhook' => 12101, 'heartbeat' => 13101,
    ];

    private string $baseUrl;

    public function __construct(public readonly Timeline $timeline, ?string $baseUrl = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? (string) config('migrator.forge.base_url'), '/');
    }

    /**
     * Seed the organisation and take over Http.
     *
     * @param  array{isolated?: bool, zero_downtime?: bool, deploy_key?: bool, redis_host?: string, full?: bool, crowded?: bool, scheduler_by_hand?: bool}  $site  variations of the source site
     */
    public static function install(Timeline $timeline, array $site = []): self
    {
        $fake = new self($timeline);
        $fake->seed($site);

        Http::fake(fn (Request $request) => $fake->handle($request));

        return $fake;
    }

    // ------------------------------------------------------------------
    // What tests ask
    // ------------------------------------------------------------------

    /**
     * Recorded requests, optionally narrowed by method and a path pattern
     * ("*" matches anything, as in Str::is).
     *
     * @return Collection<int, array{seq: int, method: string, path: string, query: array, body: array, status: int}>
     */
    public function requests(?string $method = null, ?string $pattern = null, int $sinceSeq = 0): Collection
    {
        return collect($this->requests)
            ->filter(fn (array $request) => $request['seq'] >= $sinceSeq)
            ->filter(fn (array $request) => $method === null || $request['method'] === strtoupper($method))
            ->filter(fn (array $request) => $pattern === null || Str::is($pattern, $request['path']))
            ->values();
    }

    /** Requests that change something (anything but GET). */
    public function writes(?string $pattern = null, int $sinceSeq = 0): Collection
    {
        return $this->requests(null, $pattern, $sinceSeq)->filter(fn (array $request) => $request['method'] !== 'GET')->values();
    }

    /** "POST /orgs/acme/servers/202/sites", for readable assertions. */
    public function writeLines(?string $pattern = null, int $sinceSeq = 0): array
    {
        return $this->writes($pattern, $sinceSeq)->map(fn (array $request) => $request['method'].' '.$request['path'])->all();
    }

    public function serverPath(int $server): string
    {
        return '/orgs/'.self::ORG.'/servers/'.$server;
    }

    public function sitePath(int $server, int $site): string
    {
        return $this->serverPath($server).'/sites/'.$site;
    }

    public function sourceSitePath(): string
    {
        return $this->sitePath(self::SOURCE_SERVER, self::SOURCE_SITE);
    }

    /** The site with this name on a server, or null. */
    public function siteNamed(int $server, string $name): ?array
    {
        return collect($this->sites)->first(fn (array $site) => $site['server_id'] === $server && $site['name'] === $name);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function sitesOn(int $server): Collection
    {
        return collect($this->sites)->where('server_id', $server)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function databasesOn(int $server): Collection
    {
        return collect($this->databases)->where('server_id', $server)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function databaseUsersOn(int $server): Collection
    {
        return collect($this->databaseUsers)->where('server_id', $server)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function jobsOf(int $site): Collection
    {
        return collect($this->jobs)->where('site_id', $site)->values();
    }

    /** Whether the API accepts an isolated site's own user for a background process (its description says no). */
    public bool $processesMayRunAsSiteUser = false;

    /** Set to make new sites come out with this web directory, whatever was asked for. */
    public ?string $createsSitesWithWebDirectory = null;

    /**
     * A background process made in Forge's own pages, which are not bound by what the API accepts.
     *
     * @param  array{command: string, user: string, directory?: ?string, processes?: int}  $process
     */
    public function createProcessByHand(int $site, array $process): int
    {
        $id = $this->nextId('process');

        $this->processes[$id] = [
            'id' => $id, 'server_id' => $this->sites[$site]['server_id'], 'site_id' => $site, 'name' => $process['command'],
            'command' => $process['command'], 'user' => $process['user'], 'directory' => $process['directory'] ?? null,
            'processes' => $process['processes'] ?? 1, 'status' => 'running', 'created_at' => $this->now(),
            'startsecs' => null, 'stopwaitsecs' => null, 'stopsignal' => null,
        ];

        return $id;
    }

    /** @return Collection<int, array<string, mixed>> */
    public function processesOf(int $site): Collection
    {
        return collect($this->processes)->where('site_id', $site)->values();
    }

    public function integrationEnabled(int $site, string $name): bool
    {
        return (bool) $this->sites[$site]['integrations'][$name]['enabled'];
    }

    /**
     * A certificate that turns up active on a domain without the tool seeing it
     * arrive: a clone Forge finished late, or one somebody installed in Forge.
     */
    public function certificateAppears(int $site, string $domain, string $type = 'letsencrypt'): int
    {
        $domainId = collect($this->sites[$site]['domains'])->firstWhere('name', $domain)['id'];
        $id = $this->nextId('certificate');

        foreach ($this->sites[$site]['domains'][$domainId]['certificates'] as $existing => $certificate) {
            $this->sites[$site]['domains'][$domainId]['certificates'][$existing]['active'] = false;
        }

        $this->sites[$site]['domains'][$domainId]['certificates'][$id] = [
            'id' => $id, 'type' => $type, 'verification_method' => 'http-01', 'key_type' => 'ecdsa', 'preferred_chain' => null,
            'request_status' => 'created', 'status' => 'installed', 'active' => true, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];
        $this->syncTls($site);

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function activeCertificate(int $site, string $domain): ?array
    {
        $record = collect($this->sites[$site]['domains'])->firstWhere('name', $domain);

        return collect($record['certificates'] ?? [])->firstWhere('active', true);
    }

    /**
     * Answer the next matching request(s) with an error instead.
     *
     * @param  bool  $apply  true: Forge does the work but the answer is lost — what a time-out looks like
     */
    public function failNext(string $method, string $pattern, int $status = 500, array $body = ['message' => 'Server Error'], bool $apply = false, int $times = 1): void
    {
        $this->faults[] = ['method' => strtoupper($method), 'pattern' => $pattern, 'status' => $status, 'body' => $body, 'apply' => $apply, 'times' => $times];
    }

    // ------------------------------------------------------------------
    // Seed
    // ------------------------------------------------------------------

    /** @param  array{isolated?: bool, zero_downtime?: bool, deploy_key?: bool, redis_host?: string, full?: bool, crowded?: bool, scheduler_by_hand?: bool}  $options */
    public function seed(array $options = []): void
    {
        $isolated = (bool) ($options['isolated'] ?? false);
        $zeroDowntime = (bool) ($options['zero_downtime'] ?? false);
        $user = $isolated ? 'acme' : 'forge';
        $root = '/home/'.$user.'/'.self::DOMAIN;
        $app = $root.($zeroDowntime ? '/current' : '');
        $stamp = '2026-11-01T09:00:00.000000Z';

        foreach ([[self::SOURCE_SERVER, 'old-web', self::SOURCE_IP, '10.0.0.10'], [self::TARGET_SERVER, 'new-web', self::TARGET_IP, '10.0.0.20']] as [$id, $name, $ip, $private]) {
            $this->servers[$id] = [
                'id' => $id, 'credential_id' => 7, 'name' => $name, 'slug' => $name, 'type' => 'app', 'ubuntu_version' => '24.04',
                'ssh_port' => 22, 'provider' => 'ocean2', 'identifier' => (string) (900000 + $id), 'size' => 's-2vcpu-4gb', 'region' => 'ams3',
                'php_version' => 'php84', 'php_cli_version' => 'php84', 'opcache_status' => 'enabled', 'database_type' => 'mysql8',
                'db_status' => null, 'redis_status' => null, 'ip_address' => $ip, 'private_ip_address' => $private, 'revoked' => false,
                'created_at' => $stamp, 'updated_at' => $stamp, 'connection_status' => 'successful', 'timezone' => 'UTC',
                'local_public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI'.$name.' forge@'.$name, 'is_ready' => true,
            ];

            $this->phpVersions[$id] = [
                ['id' => $id * 10 + 1, 'version' => '8.3', 'binary_name' => 'php8.3', 'patch_version' => '8.3.20', 'package_version' => '8.3.20-1', 'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp],
                ['id' => $id * 10 + 2, 'version' => '8.4', 'binary_name' => 'php8.4', 'patch_version' => '8.4.10', 'package_version' => '8.4.10-1', 'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp],
            ];
        }

        // ---- the site to migrate ---------------------------------------
        $this->sites[self::SOURCE_SITE] = $this->blankSite(self::SOURCE_SITE, self::SOURCE_SERVER, [
            'name' => self::DOMAIN,
            'user' => $user,
            'isolated' => $isolated,
            'zero_downtime_deployments' => $zeroDowntime,
            'shared_paths' => $zeroDowntime ? ['storage' => 'storage'] : [],
            'deployment_retention' => $zeroDowntime ? 4 : null,
            'quick_deploy' => true,
            'database' => self::DATABASE,
            'repository' => ['provider' => 'github', 'url' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'status' => 'installed'],
            'env' => str_replace('REDIS_HOST=127.0.0.1', 'REDIS_HOST='.($options['redis_host'] ?? '127.0.0.1'), self::sourceEnv()),
            'script' => ['content' => self::sourceScript($app), 'auto_source' => true],
            'healthcheck' => 'https://'.self::DOMAIN.'/up',
            'deploy_key' => ($options['deploy_key'] ?? false) ? 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOldSiteDeployKey forge-'.self::DOMAIN : null,
            'created_at' => $stamp,
        ]);

        $site = &$this->sites[self::SOURCE_SITE];

        $site['domains'][self::PRIMARY_DOMAIN] = [
            'id' => self::PRIMARY_DOMAIN, 'name' => self::DOMAIN, 'type' => 'primary', 'status' => 'enabled',
            'www_redirect_type' => 'none', 'allow_wildcard_subdomains' => false, 'created_at' => $stamp, 'updated_at' => $stamp,
            'certificates' => [self::CERTIFICATE => [
                'id' => self::CERTIFICATE, 'type' => 'letsencrypt', 'verification_method' => 'http-01', 'key_type' => 'ecdsa',
                'preferred_chain' => null, 'request_status' => 'created', 'status' => 'installed', 'active' => true,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]],
        ];
        $site['domains'][self::ALIAS_DOMAIN] = [
            'id' => self::ALIAS_DOMAIN, 'name' => self::ALIAS, 'type' => 'alias', 'status' => 'enabled',
            'www_redirect_type' => 'none', 'allow_wildcard_subdomains' => false, 'created_at' => $stamp, 'updated_at' => $stamp,
            'certificates' => [],
        ];

        $site['redirect_rules'][self::REDIRECT_RULE] = [
            'id' => self::REDIRECT_RULE, 'from' => '/old-shop', 'to' => '/shop', 'type' => 'permanent', 'status' => 'installed',
            'created_at' => $stamp, 'updated_at' => $stamp,
        ];
        $site['webhooks'][self::WEBHOOK] = [
            'id' => self::WEBHOOK, 'url' => 'https://hooks.example.com/deployed', 'created_at' => $stamp, 'updated_at' => $stamp,
        ];
        $site['deployments'][10001] = [
            'id' => 10001, 'commit' => ['hash' => $this->head, 'author' => 'Dana Dev', 'message' => 'Release 41', 'branch' => 'main'],
            'type' => 'push', 'status' => 'finished', 'started_at' => $stamp, 'ended_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp,
        ];

        $site['integrations']['laravel-scheduler'] = ['enabled' => true, 'job_id' => self::SCHEDULER_JOB];
        $site['integrations']['horizon'] = ['enabled' => true, 'process_id' => self::HORIZON_PROCESS];

        if ($options['full'] ?? false) {
            // Everything else a Laravel site on Forge can have.
            $site['env'] .= "OCTANE_SERVER=swoole\n";
            $site['integrations']['octane'] = ['enabled' => true, 'process_id' => self::OCTANE_PROCESS, 'port' => 8000];
            $site['integrations']['reverb'] = ['enabled' => true, 'process_id' => self::REVERB_PROCESS, 'host' => 'ws.'.self::DOMAIN, 'port' => 8080, 'connections' => 2000];
            $site['integrations']['inertia'] = ['enabled' => true, 'process_id' => self::INERTIA_PROCESS];
            $site['integrations']['pulse'] = ['enabled' => true, 'process_id' => self::PULSE_PROCESS];

            foreach ([
                self::OCTANE_PROCESS => ['Octane', 'artisan octane:start --server=swoole --port=8000'],
                self::REVERB_PROCESS => ['Reverb', 'artisan reverb:start --host=ws.'.self::DOMAIN.' --port=8080'],
                self::INERTIA_PROCESS => ['Inertia', 'artisan inertia:start-ssr'],
                self::PULSE_PROCESS => ['Pulse', 'artisan pulse:check'],
            ] as $id => [$name, $command]) {
                $this->processes[$id] = [
                    'id' => $id, 'server_id' => self::SOURCE_SERVER, 'site_id' => self::SOURCE_SITE, 'name' => $name,
                    'command' => 'php8.4 '.$command, 'user' => $user, 'directory' => $app, 'processes' => 1, 'status' => 'running', 'created_at' => $stamp,
                ];
            }

            $site['composer_credentials'][] = ['id' => 'nova.laravel.com', 'repository' => 'nova.laravel.com', 'username' => 'dana@example.com', 'password' => self::COMPOSER_PASSWORD];
            $site['npm_credentials'][] = ['id' => 'npm.fontawesome.com', 'registry' => 'npm.fontawesome.com', 'token' => self::NPM_TOKEN, 'scopes' => ['@fortawesome']];
            $site['heartbeats'][self::HEARTBEAT] = [
                'id' => self::HEARTBEAT, 'name' => 'Nightly reports', 'status' => 'beating', 'grace_period' => 5, 'frequency' => 1440,
                'custom_frequency' => null, 'ping_url' => 'https://forge.laravel.com/api/heartbeat/ping/old-site-token',
            ];
            $site['security_rules'][14001] = ['id' => 14001, 'name' => 'Staff only', 'path' => '/admin', 'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp];
        }

        unset($site);

        $this->jobs[self::SCHEDULER_JOB] = [
            'id' => self::SCHEDULER_JOB, 'server_id' => self::SOURCE_SERVER, 'site_id' => self::SOURCE_SITE, 'name' => 'Laravel Scheduler',
            'command' => "php8.4 {$app}/artisan schedule:run", 'user' => $user, 'frequency' => 'minutely', 'cron' => '* * * * *', 'status' => 'installed',
        ];
        $this->jobs[self::CRON_JOB] = [
            'id' => self::CRON_JOB, 'server_id' => self::SOURCE_SERVER, 'site_id' => self::SOURCE_SITE, 'name' => 'Nightly reports',
            'command' => "php8.4 {$app}/artisan reports:send --daily", 'user' => $user, 'frequency' => 'custom', 'cron' => '30 2 * * *', 'status' => 'installed',
        ];
        $this->jobs[6003] = [
            'id' => 6003, 'server_id' => self::SOURCE_SERVER, 'site_id' => null, 'name' => 'Clean apt',
            'command' => 'apt-get autoremove -y', 'user' => 'root', 'frequency' => 'weekly', 'cron' => '0 0 * * 0', 'status' => 'installed',
        ];

        $this->processes[self::HORIZON_PROCESS] = [
            'id' => self::HORIZON_PROCESS, 'server_id' => self::SOURCE_SERVER, 'site_id' => self::SOURCE_SITE, 'name' => 'Horizon',
            'command' => 'php8.4 artisan horizon', 'user' => $user, 'directory' => $app, 'processes' => 1, 'status' => 'running', 'created_at' => $stamp,
        ];
        $this->processes[self::WORKER_PROCESS] = [
            'id' => self::WORKER_PROCESS, 'server_id' => self::SOURCE_SERVER, 'site_id' => self::SOURCE_SITE, 'name' => 'Email worker',
            'command' => 'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90', 'user' => $user,
            'directory' => $app, 'processes' => 2, 'status' => 'running', 'created_at' => $stamp,
        ];

        // ---- what already lives on the target server --------------------
        $this->databases[self::OTHER_DATABASE] = ['id' => self::OTHER_DATABASE, 'server_id' => self::TARGET_SERVER, 'name' => 'other_app', 'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp];
        $this->databases[self::ARCHIVE_DATABASE] = ['id' => self::ARCHIVE_DATABASE, 'server_id' => self::TARGET_SERVER, 'name' => self::DATABASE.'_archive', 'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp];
        $this->databaseUsers[self::OTHER_DATABASE_USER] = [
            'id' => self::OTHER_DATABASE_USER, 'server_id' => self::TARGET_SERVER, 'name' => 'other_app', 'status' => 'installed',
            'password' => 'other-app-db-password', 'database_ids' => [self::OTHER_DATABASE], 'created_at' => $stamp, 'updated_at' => $stamp,
        ];

        $this->sites[self::OTHER_SITE] = $this->blankSite(self::OTHER_SITE, self::TARGET_SERVER, [
            'name' => 'other.example.org',
            'database' => 'other_app',
            'repository' => ['provider' => 'github', 'url' => 'git@github.com:acme/other.git', 'branch' => 'main', 'status' => 'installed'],
            'env' => "APP_NAME=Other\nDB_DATABASE=other_app\nDB_USERNAME=other_app\nDB_PASSWORD=other-app-db-password\n",
            'created_at' => $stamp,
        ]);
        $this->sites[self::OTHER_SITE]['domains'][8050] = [
            'id' => 8050, 'name' => 'other.example.org', 'type' => 'primary', 'status' => 'enabled', 'www_redirect_type' => 'none',
            'allow_wildcard_subdomains' => false, 'created_at' => $stamp, 'updated_at' => $stamp, 'certificates' => [],
        ];
        $this->sites[self::OTHER_SITE]['integrations']['laravel-scheduler'] = ['enabled' => true, 'job_id' => self::OTHER_JOB];
        $this->jobs[self::OTHER_JOB] = [
            'id' => self::OTHER_JOB, 'server_id' => self::TARGET_SERVER, 'site_id' => self::OTHER_SITE, 'name' => 'Laravel Scheduler',
            'command' => 'php8.4 /home/forge/other.example.org/artisan schedule:run', 'user' => 'forge', 'frequency' => 'minutely', 'cron' => '* * * * *', 'status' => 'installed',
        ];
        $this->processes[self::OTHER_PROCESS] = [
            'id' => self::OTHER_PROCESS, 'server_id' => self::TARGET_SERVER, 'site_id' => self::OTHER_SITE, 'name' => 'Worker',
            'command' => 'php8.4 artisan queue:work', 'user' => 'forge', 'directory' => '/home/forge/other.example.org',
            'processes' => 1, 'status' => 'running', 'created_at' => $stamp,
        ];

        if ($options['scheduler_by_hand'] ?? false) {
            // The scheduler integration is off; the same cron entry was made by hand instead.
            $this->sites[self::SOURCE_SITE]['integrations']['laravel-scheduler'] = ['enabled' => false, 'job_id' => null];
            $this->jobs[self::SCHEDULER_JOB]['name'] = 'Scheduler';
        }

        if ($options['crowded'] ?? false) {
            $this->crowd(self::SOURCE_SERVER);
            $this->crowd(self::TARGET_SERVER);

            // …and more redirect rules on the old site than one page of its list holds.
            foreach (range(1, self::CROWD) as $i) {
                $this->sites[self::SOURCE_SITE]['redirect_rules'][11500 + $i] = [
                    'id' => 11500 + $i, 'from' => sprintf('/campaign-%02d', $i), 'to' => sprintf('/shop?campaign=%02d', $i), 'type' => 'redirect',
                    'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp,
                ];
            }
        }
    }

    /**
     * Fill a server with other people's sites, databases, database users,
     * cron entries and background processes: more of each than one page
     * of a list holds, and listed before anything that is already there
     * or is made later. Whatever a migration looks for is then never on
     * the first page.
     */
    public function crowd(int $server): void
    {
        $stamp = '2026-10-01T09:00:00.000000Z';
        $sites = $databases = $users = $jobs = $processes = [];

        foreach (range(1, self::CROWD) as $i) {
            $id = $server * 1000 + $i;
            // Sorts before the migrated site's name; its database is a partial match for the migrated one.
            $name = sprintf('aa-tenant-%02d.example.net', $i);
            $database = sprintf('%s_copy_%02d', self::DATABASE, $i);

            $sites[100000 + $id] = $this->blankSite(100000 + $id, $server, ['name' => $name, 'database' => $database, 'created_at' => $stamp]);
            $sites[100000 + $id]['domains'][800000 + $id] = [
                'id' => 800000 + $id, 'name' => $name, 'type' => 'primary', 'status' => 'enabled', 'www_redirect_type' => 'none',
                'allow_wildcard_subdomains' => false, 'created_at' => $stamp, 'updated_at' => $stamp, 'certificates' => [],
            ];
            $sites[100000 + $id]['integrations']['laravel-scheduler'] = ['enabled' => true, 'job_id' => 600000 + $id];

            $databases[300000 + $id] = ['id' => 300000 + $id, 'server_id' => $server, 'name' => $database, 'status' => 'installed', 'created_at' => $stamp, 'updated_at' => $stamp];
            $users[400000 + $id] = [
                'id' => 400000 + $id, 'server_id' => $server, 'name' => $database, 'status' => 'installed',
                'password' => 'tenant-password-'.$i, 'database_ids' => [300000 + $id], 'created_at' => $stamp, 'updated_at' => $stamp,
            ];
            $jobs[600000 + $id] = [
                'id' => 600000 + $id, 'server_id' => $server, 'site_id' => 100000 + $id, 'name' => 'Laravel Scheduler',
                'command' => "php8.4 /home/forge/{$name}/artisan schedule:run", 'user' => 'forge', 'frequency' => 'minutely', 'cron' => '* * * * *', 'status' => 'installed',
            ];
            $processes[700000 + $id] = [
                'id' => 700000 + $id, 'server_id' => $server, 'site_id' => 100000 + $id, 'name' => 'Worker',
                'command' => 'php8.4 artisan queue:work redis --queue=emails --sleep=3 --tries=3 --timeout=90', 'user' => 'forge',
                'directory' => "/home/forge/{$name}", 'processes' => 1, 'status' => 'running', 'created_at' => $stamp,
            ];
        }

        $this->sites = $sites + $this->sites;
        $this->databases = $databases + $this->databases;
        $this->databaseUsers = $users + $this->databaseUsers;
        $this->jobs = $jobs + $this->jobs;
        $this->processes = $processes + $this->processes;
    }

    /** Everything crowd() put on a server, to compare before and after. */
    public function crowdOn(int $server): array
    {
        $mine = fn (array $items) => collect($items)->where('server_id', $server)->filter(fn (array $item) => $item['id'] >= 100000)->values()->all();

        return [
            'sites' => $mine($this->sites), 'databases' => $mine($this->databases), 'database users' => $mine($this->databaseUsers),
            'cron entries' => $mine($this->jobs), 'background processes' => $mine($this->processes),
        ];
    }

    public static function sourceEnv(): string
    {
        return implode("\n", [
            'APP_NAME="Acme Shop"',
            'APP_ENV=production',
            'APP_KEY=base64:c2VjcmV0LWtleS1mb3ItdGhlLWFjbWUtc2hvcC1hcHA=',
            'APP_DEBUG=false',
            'APP_URL=https://'.self::DOMAIN,
            '',
            'DB_CONNECTION=mysql',
            'DB_HOST=localhost',
            'DB_PORT=3306',
            'DB_DATABASE='.self::DATABASE,
            'DB_USERNAME=forge',
            'DB_PASSWORD="'.self::SOURCE_DB_PASSWORD.'"',
            '',
            'CACHE_STORE=redis',
            'QUEUE_CONNECTION=redis',
            'SESSION_DRIVER=redis',
            '',
            'REDIS_CLIENT=phpredis',
            'REDIS_HOST=127.0.0.1',
            'REDIS_PASSWORD=null',
            'REDIS_PORT=6379',
            '',
            'MAIL_MAILER=smtp',
            'MAIL_HOST=smtp.mailgun.org',
            'MAIL_PASSWORD=mailgun-smtp-secret',
            '',
            '# Payments',
            'STRIPE_SECRET='.self::STRIPE_SECRET,
            'FEATURE_NEW_CHECKOUT=true',
        ])."\n";
    }

    public static function sourceScript(string $app): string
    {
        return implode("\n", [
            'cd '.$app,
            'git pull origin $FORGE_SITE_BRANCH',
            '',
            '$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader',
            'npm ci && npm run build',
            '',
            '( flock -w 10 9 || exit 1',
            "    echo 'Restarting FPM...'; sudo -S service \$FORGE_PHP_FPM reload ) 9>/tmp/fpmlock",
            '',
            'if [ -f artisan ]; then',
            '    $FORGE_PHP artisan migrate --force',
            '    $FORGE_PHP artisan horizon:terminate',
            'fi',
        ])."\n";
    }

    /** @param  array<string, mixed>  $values */
    private function blankSite(int $id, int $server, array $values): array
    {
        $stamp = $values['created_at'] ?? now()->toIso8601String();

        return $values + [
            'id' => $id,
            'server_id' => $server,
            'name' => 'site-'.$id,
            'status' => 'installed',
            'user' => 'forge',
            'web_directory' => '/public',
            'root_directory' => '/',
            'php_version' => 'php84',
            'quick_deploy' => false,
            'isolated' => false,
            'shared_paths' => [],
            'repository' => ['provider' => 'github', 'url' => null, 'branch' => null, 'status' => null],
            'database' => null,
            'zero_downtime_deployments' => false,
            'deployment_retention' => null,
            'wildcards' => false,
            'app_type' => 'Laravel',
            'healthcheck' => null,
            'deploy_key' => null,
            'env' => '',
            'script' => ['content' => "cd \$FORGE_SITE_PATH\ngit pull origin \$FORGE_SITE_BRANCH\n\$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader\n", 'auto_source' => true],
            'nginx' => "server {\n    server_name ".($values['name'] ?? 'site-'.$id).";\n}\n",
            'domains' => [],
            'integrations' => [
                'laravel-scheduler' => ['enabled' => false, 'job_id' => null],
                'horizon' => ['enabled' => false, 'process_id' => null],
                'octane' => ['enabled' => false, 'process_id' => null, 'port' => null],
                'reverb' => ['enabled' => false, 'process_id' => null, 'host' => null, 'port' => null, 'connections' => null],
                'pulse' => ['enabled' => false, 'process_id' => null],
                'inertia' => ['enabled' => false, 'process_id' => null],
                'laravel-maintenance' => ['enabled' => false],
            ],
            'redirect_rules' => [],
            'security_rules' => [],
            'webhooks' => [],
            'heartbeats' => [],
            'composer_credentials' => [],
            'npm_credentials' => [],
            'deployments' => [],
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    public function handle(Request $request): mixed
    {
        $url = $request->url();

        // Not Forge: leave it to Http::preventStrayRequests().
        if (! str_starts_with($url, $this->baseUrl.'/')) {
            return null;
        }

        $path = (string) parse_url(substr($url, strlen($this->baseUrl)), PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $method = strtoupper($request->method());
        $body = $method === 'GET' ? [] : (json_decode($request->body(), true) ?? []);

        $seq = $this->timeline->add('forge', ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body]);

        try {
            [$status, $payload] = $this->respond($request, $method, $path, $query, $body);
        } catch (FakeForgeAbort $abort) {
            [$status, $payload] = [$abort->status, $abort->body];
        }

        $this->requests[] = ['seq' => $seq, 'method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'status' => $status];
        $this->timeline->amend($seq, ['status' => $status]);

        return Http::response($payload, $status, ['Content-Type' => $status >= 400 ? 'application/json' : 'application/vnd.api+json']);
    }

    /** @return array{0: int, 1: array|null} */
    private function respond(Request $request, string $method, string $path, array $query, array $body): array
    {
        if (($request->header('Authorization')[0] ?? null) !== 'Bearer '.self::TOKEN) {
            return [401, ['message' => 'Unauthenticated.']];
        }

        [$handler, $parameters] = $this->route($method, $path);

        foreach ($this->faults as $index => $fault) {
            if ($fault['method'] === $method && Str::is($fault['pattern'], $path)) {
                if (--$this->faults[$index]['times'] <= 0) {
                    unset($this->faults[$index]);
                }

                if ($fault['apply']) {
                    $this->{$handler}($parameters, $body, $query);
                }

                return [$fault['status'], $fault['body']];
            }
        }

        return $this->{$handler}($parameters, $body, $query);
    }

    /** @return array{0: string, 1: array<string, int|string>} */
    private function route(string $method, string $path): array
    {
        $server = '/orgs/{org}/servers/{server}';
        $site = $server.'/sites/{site}';

        $routes = [
            'GET /user' => 'showUser',
            'GET /orgs/{org}/servers' => 'listServers',
            "GET {$server}" => 'showServer',
            "GET {$server}/php/versions" => 'listPhpVersions',
            "GET {$server}/php/max-upload-size" => 'showMaxUploadSize',
            "GET {$server}/php/max-execution-time" => 'showMaxExecutionTime',
            "GET {$server}/ssh-keys" => 'listSshKeys',
            "POST {$server}/ssh-keys" => 'createSshKey',
            "DELETE {$server}/ssh-keys/{id}" => 'deleteSshKey',
            "GET {$server}/database/schemas" => 'listDatabases',
            "POST {$server}/database/schemas" => 'createDatabase',
            "GET {$server}/database/schemas/{id}" => 'showDatabase',
            "DELETE {$server}/database/schemas/{id}" => 'deleteDatabase',
            "GET {$server}/database/users" => 'listDatabaseUsers',
            "POST {$server}/database/users" => 'createDatabaseUser',
            "GET {$server}/database/users/{id}" => 'showDatabaseUser',
            "DELETE {$server}/database/users/{id}" => 'deleteDatabaseUser',
            "GET {$server}/scheduled-jobs" => 'listServerJobs',
            "GET {$server}/background-processes" => 'listProcesses',
            "POST {$server}/background-processes" => 'createProcess',
            "GET {$server}/background-processes/{id}" => 'showProcess',
            "DELETE {$server}/background-processes/{id}" => 'deleteProcess',
            "POST {$server}/background-processes/{id}/actions" => 'processAction',
            'GET /orgs/{org}/sites/{site}' => 'showSite',
            "GET {$server}/sites" => 'listSites',
            "POST {$server}/sites" => 'createSite',
            "DELETE {$site}" => 'deleteSite',
            "GET {$site}/domains" => 'listDomains',
            "POST {$site}/domains" => 'createDomain',
            "GET {$site}/domains/{domain}/certificates/active" => 'showActiveCertificate',
            "GET {$site}/domains/{domain}/certificates/{id}" => 'showCertificate',
            "POST {$site}/domains/{domain}/certificates" => 'createCertificate',
            "POST {$site}/domains/{domain}/certificates/{id}/actions" => 'certificateAction',
            "GET {$site}/environment" => 'showEnvironment',
            "PUT {$site}/environment" => 'updateEnvironment',
            "GET {$site}/deployments/script" => 'showScript',
            "PUT {$site}/deployments/script" => 'updateScript',
            "GET {$site}/deployments/status" => 'showDeploymentStatus',
            "POST {$site}/deployments/push-to-deploy" => 'enablePushToDeploy',
            "DELETE {$site}/deployments/push-to-deploy" => 'disablePushToDeploy',
            "GET {$site}/deployments" => 'listDeployments',
            "POST {$site}/deployments" => 'createDeployment',
            "GET {$site}/deployments/{id}" => 'showDeployment',
            "GET {$site}/deployments/{id}/log" => 'showDeploymentLog',
            "GET {$site}/deploy-key" => 'showDeployKey',
            "GET {$site}/integrations/{integration}" => 'showIntegration',
            "POST {$site}/integrations/{integration}" => 'enableIntegration',
            "DELETE {$site}/integrations/{integration}" => 'disableIntegration',
            "GET {$site}/scheduled-jobs" => 'listSiteJobs',
            "POST {$site}/scheduled-jobs" => 'createSiteJob',
            "DELETE {$site}/scheduled-jobs/{id}" => 'deleteSiteJob',
            "GET {$site}/redirect-rules" => 'listRedirectRules',
            "POST {$site}/redirect-rules" => 'createRedirectRule',
            "GET {$site}/security-rules" => 'listSecurityRules',
            "GET {$site}/webhooks" => 'listWebhooks',
            "POST {$site}/webhooks" => 'createWebhook',
            "DELETE {$site}/webhooks/{id}" => 'deleteWebhook',
            "GET {$site}/heartbeats" => 'listHeartbeats',
            "POST {$site}/heartbeats" => 'createHeartbeat',
            "DELETE {$site}/heartbeats/{id}" => 'deleteHeartbeat',
            "GET {$site}/composer/credentials" => 'listComposerCredentials',
            "POST {$site}/composer/credentials" => 'createComposerCredential',
            "GET {$site}/npm/credentials" => 'listNpmCredentials',
            "POST {$site}/npm/credentials" => 'createNpmCredential',
            "GET {$site}/healthcheck" => 'showHealthcheck',
            "PUT {$site}/healthcheck" => 'updateHealthcheck',
            "GET {$site}/nginx" => 'showNginx',
        ];

        foreach ($routes as $route => $handler) {
            [$routeMethod, $pattern] = explode(' ', $route, 2);

            if ($routeMethod !== $method) {
                continue;
            }

            $regex = preg_replace_callback('/\{(\w+)\}/', fn (array $m) => match ($m[1]) {
                'org' => '(?<org>[^/]+)',
                'integration' => '(?<integration>[a-z-]+)',
                default => '(?<'.$m[1].'>\d+)',
            }, $pattern);

            if (preg_match('#^'.$regex.'$#', $path, $m)) {
                $parameters = array_map(
                    fn ($value) => ctype_digit((string) $value) ? (int) $value : $value,
                    array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY),
                );

                if (isset($parameters['org']) && $parameters['org'] !== self::ORG) {
                    throw new FakeForgeAbort(404, ['message' => 'Not found.']);
                }

                return [$handler, $parameters];
            }
        }

        throw new LogicException("FakeForge has no route for {$method} {$path}: the Forge API v2 document has no such operation, or the fake does not implement it.");
    }

    // ------------------------------------------------------------------
    // Account and servers
    // ------------------------------------------------------------------

    private function showUser(): array
    {
        return $this->one('users', 1, ['name' => 'Test User', 'email' => 'user@example.com', 'created_at' => null, 'updated_at' => null]);
    }

    private function listServers(array $p, array $body, array $query): array
    {
        return $this->many('servers', array_values($this->servers), $query, [
            'filters' => ['ip_address', 'name', 'region', 'size', 'provider', 'ubuntu_version', 'php_version', 'database_type'],
            'sorts' => ['name', 'provider', 'ubuntu_version', 'region', 'php_version', 'created_at', 'updated_at'],
        ]);
    }

    private function showServer(array $p): array
    {
        return $this->one('servers', $p['server'], $this->serverOr404($p['server']));
    }

    private function listPhpVersions(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        return $this->many('phpVersions', $this->phpVersions[$p['server']], $query, ['filters' => ['status', 'version'], 'sorts' => ['version', 'created_at']]);
    }

    private function showMaxUploadSize(array $p): array
    {
        $this->serverOr404($p['server']);

        return $this->one('phpMaxUploadSizes', $p['server'], ['max_upload_size' => 100]);
    }

    private function showMaxExecutionTime(array $p): array
    {
        $this->serverOr404($p['server']);

        return $this->one('phpMaxExecutionTimes', $p['server'], ['max_execution_time' => 60]);
    }

    // ------------------------------------------------------------------
    // SSH keys
    // ------------------------------------------------------------------

    private function listSshKeys(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        return $this->many('keys', collect($this->sshKeys)->where('server_id', $p['server'])->values()->all(), $query, ['filters' => ['name', 'user']], hidden: ['server_id', 'key']);
    }

    private function createSshKey(array $p, array $body): array
    {
        $server = $this->serverOr404($p['server']);

        $this->validate($body, ['name' => 'required|string', 'key' => 'required|string', 'user' => 'nullable|string']);

        if (! preg_match('/^(ssh-(ed25519|rsa)|ecdsa-sha2-\S+) [A-Za-z0-9+\/=]+( .*)?$/', trim($body['key']))) {
            $this->invalid('key', 'The key field must be a valid public key.');
        }

        $user = $body['user'] ?? 'forge';

        // A key can only be given to a unix user that exists: forge, or a site's isolated user.
        if (! in_array($user, $this->unixUsers($p['server']), true)) {
            $this->invalid('user', 'The selected user is invalid.');
        }

        $id = $this->nextId('ssh_key');
        $this->sshKeys[$id] = [
            'id' => $id, 'server_id' => $p['server'], 'name' => $body['name'], 'user' => $user, 'status' => 'installed',
            'key' => trim($body['key']), 'created_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];

        $this->machines?->server($server['ip_address'])->authorize($user, trim($body['key']));

        return [202, null];
    }

    private function deleteSshKey(array $p): array
    {
        $server = $this->serverOr404($p['server']);
        $key = $this->sshKeys[$p['id']] ?? null;

        if (! $key || $key['server_id'] !== $p['server']) {
            $this->notFound();
        }

        unset($this->sshKeys[$p['id']]);
        $this->machines?->server($server['ip_address'])->deauthorize($key['user'], $key['key']);

        return [202, null];
    }

    /** @return array<int, string> */
    private function unixUsers(int $server): array
    {
        return collect($this->sites)->where('server_id', $server)->pluck('user')->push('forge')->push('root')->unique()->values()->all();
    }

    // ------------------------------------------------------------------
    // Databases
    // ------------------------------------------------------------------

    private function listDatabases(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        return $this->many('databases', $this->databasesOn($p['server'])->all(), $query, [
            'filters' => ['name', 'status'], 'sorts' => ['name', 'created_at', 'updated_at'],
        ], hidden: ['server_id']);
    }

    private function createDatabase(array $p, array $body): array
    {
        $server = $this->serverOr404($p['server']);

        $this->validate($body, ['name' => 'required|string', 'user' => 'nullable|string', 'password' => 'nullable|string']);

        if (! preg_match('/^[A-Za-z0-9_]+$/', $body['name'])) {
            $this->invalid('name', 'The name field may only contain letters, numbers and underscores.');
        }

        if ($this->databasesOn($p['server'])->contains('name', $body['name'])) {
            $this->invalid('name', 'The name has already been taken.');
        }

        $id = $this->nextId('database');
        $this->databases[$id] = ['id' => $id, 'server_id' => $p['server'], 'name' => $body['name'], 'status' => 'installed', 'created_at' => $this->now(), 'updated_at' => $this->now()];

        $this->machines?->server($server['ip_address'])->createDatabase($body['name']);

        return $this->one('databases', $id, ['status' => 'installing'] + Arr::except($this->databases[$id], ['id', 'server_id']), status: 202);
    }

    private function showDatabase(array $p): array
    {
        return $this->one('databases', $p['id'], Arr::except($this->databaseOr404($p['server'], $p['id']), ['id', 'server_id']));
    }

    private function deleteDatabase(array $p): array
    {
        $database = $this->databaseOr404($p['server'], $p['id']);

        unset($this->databases[$p['id']]);

        foreach ($this->databaseUsers as $id => $user) {
            $this->databaseUsers[$id]['database_ids'] = array_values(array_diff($user['database_ids'], [$p['id']]));
        }

        $this->machines?->server($this->servers[$p['server']]['ip_address'])->dropDatabase($database['name']);

        return [202, null];
    }

    private function listDatabaseUsers(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        return $this->many('databaseUsers', $this->databaseUsersOn($p['server'])->all(), $query, [
            'filters' => ['name', 'status'], 'sorts' => ['name', 'created_at', 'updated_at'],
        ], hidden: ['server_id', 'password', 'database_ids']);
    }

    private function createDatabaseUser(array $p, array $body): array
    {
        $server = $this->serverOr404($p['server']);

        $this->validate($body, ['name' => 'required|string', 'password' => 'required|string', 'database_ids' => 'array', 'read_only' => 'boolean']);

        if (! preg_match('/^[A-Za-z0-9_]{1,32}$/', $body['name'])) {
            $this->invalid('name', 'The name field must be at most 32 letters, numbers and underscores.');
        }

        if ($this->databaseUsersOn($p['server'])->contains('name', $body['name'])) {
            $this->invalid('name', 'The name has already been taken.');
        }

        $names = [];
        foreach ($body['database_ids'] ?? [] as $databaseId) {
            $database = $this->databases[$databaseId] ?? null;

            if (! is_int($databaseId) || ! $database || $database['server_id'] !== $p['server']) {
                $this->invalid('database_ids', 'The selected database_ids is invalid.');
            }

            $names[] = $database['name'];
        }

        $id = $this->nextId('database_user');
        $this->databaseUsers[$id] = [
            'id' => $id, 'server_id' => $p['server'], 'name' => $body['name'], 'status' => 'installed', 'password' => $body['password'],
            'database_ids' => array_values($body['database_ids'] ?? []), 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];

        $this->machines?->server($server['ip_address'])->createMysqlUser($body['name'], $body['password'], $names);

        return $this->one('databaseUsers', $id, ['name' => $body['name'], 'status' => 'installing', 'created_at' => $this->now(), 'updated_at' => $this->now()], status: 202);
    }

    private function showDatabaseUser(array $p): array
    {
        return $this->one('databaseUsers', $p['id'], Arr::only($this->databaseUserOr404($p['server'], $p['id']), ['name', 'status', 'created_at', 'updated_at']));
    }

    private function deleteDatabaseUser(array $p): array
    {
        $user = $this->databaseUserOr404($p['server'], $p['id']);

        unset($this->databaseUsers[$p['id']]);
        $this->machines?->server($this->servers[$p['server']]['ip_address'])->dropMysqlUser($user['name']);

        return [202, null];
    }

    // ------------------------------------------------------------------
    // Sites
    // ------------------------------------------------------------------

    private function showSite(array $p): array
    {
        $site = $this->sites[$p['site']] ?? $this->notFound();

        return $this->one('sites', $p['site'], $this->siteAttributes($site), $this->siteRelationships($site));
    }

    private function listSites(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        $items = $this->sitesOn($p['server'])
            ->map(fn (array $site) => ['id' => $site['id'], '_rel' => $this->siteRelationships($site)] + $this->siteAttributes($site))
            ->all();

        return $this->many('sites', $items, $query, ['filters' => ['name'], 'sorts' => ['name', 'created_at', 'updated_at']]);
    }

    private function createSite(array $p, array $body): array
    {
        $server = $this->serverOr404($p['server']);

        $this->validate($body, [
            'type' => 'required|in:laravel,symfony,statamic,wordpress,phpmyadmin,php,nextjs,nuxtjs,static-html,other,custom',
            'name' => 'required|string',
            'domain_mode' => 'in:on-forge,custom',
            'www_redirect_type' => 'in:from-www,to-www,none',
            'allow_wildcard_subdomains' => 'boolean',
            'root_directory' => 'nullable|string',
            'web_directory' => 'nullable|string',
            'is_isolated' => 'boolean',
            'isolated_user' => 'string',
            'php_version' => 'in:php5,php56-old,php56,php70,php71,php72,php73,php74,php80,php81,php82,php83,php84,php85,php86',
            'zero_downtime_deployments' => 'boolean',
            'shared_paths' => 'array',
            'source_control_provider' => 'nullable|in:github,gitlab,bitbucket,gitlab-custom,custom',
            'repository' => 'nullable|string',
            'branch' => 'nullable|string',
            'database_id' => 'integer',
            'database_user_id' => 'integer',
            'install_composer_dependencies' => 'boolean',
            'generate_deploy_key' => 'boolean',
            'public_deploy_key' => 'string',
            'private_deploy_key' => 'string',
            'push_to_deploy' => 'boolean',
        ]);

        if ($this->siteNamed($p['server'], $body['name'])) {
            $this->invalid('name', 'The name has already been taken.');
        }

        $isolated = (bool) ($body['is_isolated'] ?? false);

        if ($isolated && ! preg_match('/^[a-z][\-a-z0-9_]{0,31}$/', (string) ($body['isolated_user'] ?? ''))) {
            $this->invalid('isolated_user', 'The isolated user field is required when is isolated is true.');
        }

        foreach ($body['shared_paths'] ?? [] as $shared) {
            if (! is_array($shared) || ! is_string($shared['from'] ?? null) || ! is_string($shared['to'] ?? null)) {
                $this->invalid('shared_paths', 'Each shared path needs a from and a to.');
            }
        }

        $version = $body['php_version'] ?? $server['php_version'];
        $dotted = substr($version, 3, 1).'.'.substr($version, 4);

        if (! collect($this->phpVersions[$p['server']])->contains('version', $dotted)) {
            $this->invalid('php_version', 'The selected php version is not installed on the server.');
        }

        $database = isset($body['database_id']) ? ($this->databases[$body['database_id']] ?? null) : null;
        $databaseUser = isset($body['database_user_id']) ? ($this->databaseUsers[$body['database_user_id']] ?? null) : null;

        if (isset($body['database_id']) && (! $database || $database['server_id'] !== $p['server'])) {
            $this->invalid('database_id', 'The selected database id is invalid.');
        }

        if (isset($body['database_user_id']) && (! $databaseUser || $databaseUser['server_id'] !== $p['server'])) {
            $this->invalid('database_user_id', 'The selected database user id is invalid.');
        }

        if (filled($body['repository'] ?? null) && blank($body['source_control_provider'] ?? null)) {
            $this->invalid('source_control_provider', 'The source control provider field is required when repository is present.');
        }

        $id = $this->nextId('site');
        $user = $isolated ? $body['isolated_user'] : 'forge';
        $zeroDowntime = (bool) ($body['zero_downtime_deployments'] ?? true);
        $hasRepository = filled($body['repository'] ?? null);

        $this->sites[$id] = $this->blankSite($id, $p['server'], [
            'name' => $body['name'],
            'user' => $user,
            'isolated' => $isolated,
            'web_directory' => $this->createsSitesWithWebDirectory ?? $body['web_directory'] ?? '/public',
            'root_directory' => $body['root_directory'] ?? '/',
            'php_version' => $version,
            'zero_downtime_deployments' => $zeroDowntime,
            'shared_paths' => collect($body['shared_paths'] ?? [])->mapWithKeys(fn (array $shared) => [$shared['from'] => $shared['to']])->all(),
            'deployment_retention' => $zeroDowntime ? 4 : null,
            'wildcards' => (bool) ($body['allow_wildcard_subdomains'] ?? false),
            'quick_deploy' => (bool) ($body['push_to_deploy'] ?? false),
            'database' => $database['name'] ?? null,
            'repository' => [
                'provider' => $body['source_control_provider'] ?? 'custom',
                'url' => $hasRepository ? self::repositoryUrl($body['source_control_provider'] ?? null, $body['repository']) : null,
                'branch' => $body['branch'] ?? null,
                'status' => $hasRepository ? 'installed' : null,
            ],
            // What Forge writes for a new Laravel site: the project's .env.example with the chosen database filled in.
            'env' => implode("\n", [
                'APP_NAME=Laravel', 'APP_ENV=production', 'APP_KEY=base64:bmV3LXNpdGUta2V5LWdlbmVyYXRlZC1ieS1mb3JnZQ==', 'APP_URL=http://'.$body['name'], '',
                'DB_CONNECTION=mysql', 'DB_HOST=127.0.0.1', 'DB_PORT=3306', 'DB_DATABASE='.($database['name'] ?? 'forge'),
                'DB_USERNAME='.($databaseUser['name'] ?? 'forge'), 'DB_PASSWORD=',
            ])."\n",
            'deploy_key' => $body['public_deploy_key'] ?? null,
            'deploy_key_private' => $body['private_deploy_key'] ?? null,
        ]);

        $domainId = $this->nextId('domain');
        $this->sites[$id]['domains'][$domainId] = [
            'id' => $domainId, 'name' => $body['name'], 'type' => 'primary', 'status' => 'enabled',
            'www_redirect_type' => $body['www_redirect_type'] ?? 'none', 'allow_wildcard_subdomains' => (bool) ($body['allow_wildcard_subdomains'] ?? false),
            'created_at' => $this->now(), 'updated_at' => $this->now(), 'certificates' => [],
        ];

        // A site without zero-downtime deployments is cloned into place straight away;
        // with them, the code only appears under current/ with the first deployment.
        $this->machines?->server($server['ip_address'])->installSite(
            name: $body['name'],
            user: $user,
            zeroDowntime: $zeroDowntime,
            php: 'php'.$dotted,
            installed: $hasRepository && ! $zeroDowntime && ($body['install_composer_dependencies'] ?? false),
            env: $this->sites[$id]['env'],
        );

        if ($this->newSitesStartScheduler) {
            $this->switchIntegration($id, 'laravel-scheduler', true);
        }

        $site = $this->sites[$id];
        $attributes = $this->siteAttributes($site);
        $attributes['status'] = 'installing';
        $attributes['repository']['status'] = $hasRepository ? 'installing' : null;

        return $this->one('sites', $id, $attributes, $this->siteRelationships($site), status: 202);
    }

    private function deleteSite(array $p): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        foreach ($this->jobs as $id => $job) {
            if ($job['site_id'] === $p['site']) {
                unset($this->jobs[$id]);
            }
        }

        foreach ($this->processes as $id => $process) {
            if ($process['site_id'] === $p['site']) {
                unset($this->processes[$id]);
            }
        }

        unset($this->sites[$p['site']]);
        $this->machines?->server($this->servers[$p['server']]['ip_address'])->removeSite($site['name']);

        return [202, null];
    }

    /** @return array<string, mixed> */
    private function siteAttributes(array $site): array
    {
        $latest = collect($site['deployments'])->last();

        return [
            'name' => $site['name'],
            'status' => $site['status'],
            'url' => ($this->siteUsesHttps($site) ? 'https://' : 'http://').$site['name'],
            'user' => $site['user'],
            'https' => $this->siteUsesHttps($site),
            // As the real API answers (seen in December 2026): full paths on the server,
            // "PHP 8.4" for the version and the provider's display name. The form for a
            // new site takes the directories relative to the site and the keywords.
            'web_directory' => rtrim(self::directoryOnDisk($site), '/').'/'.ltrim($site['web_directory'], '/'),
            'root_directory' => self::directoryOnDisk($site),
            'aliases' => collect($site['domains'])->where('type', 'alias')->pluck('name')->values()->all() ?: null,
            'php_version' => 'PHP '.SitePaths::dotted($site['php_version']),
            'deployment_status' => $latest['status'] ?? null,
            'quick_deploy' => $site['quick_deploy'],
            'isolated' => $site['isolated'],
            'shared_paths' => (object) $site['shared_paths'],
            'repository' => ['provider' => self::PROVIDER_NAMES[$site['repository']['provider']] ?? $site['repository']['provider']] + $site['repository'],
            'database' => $site['database'],
            'maintenance_mode' => ['enabled' => $site['integrations']['laravel-maintenance']['enabled'], 'status' => null],
            'zero_downtime_deployments' => $site['zero_downtime_deployments'],
            'deployment_retention' => $site['deployment_retention'],
            'deployment_script' => $site['script']['content'],
            'wildcards' => $site['wildcards'],
            'app_type' => $site['app_type'],
            'uses_envoyer' => false,
            'deployment_url' => 'https://forge.laravel.com/servers/'.$site['server_id'].'/sites/'.$site['id'].'/deploy/http?token=tok'.$site['id'],
            'healthcheck_url' => $site['healthcheck'],
            'created_at' => $site['created_at'],
            'updated_at' => $site['updated_at'],
        ];
    }

    /** @return array<string, mixed> */
    private function siteRelationships(array $site): array
    {
        $latest = collect($site['deployments'])->last();

        return [
            'server' => ['servers', $site['server_id']],
            'tags' => [],
            'latestDeployment' => $latest ? ['deployments', $latest['id']] : null,
        ];
    }

    private function siteUsesHttps(array $site): bool
    {
        return collect($site['domains'])->contains(fn (array $domain) => collect($domain['certificates'])->contains('active', true));
    }

    /** The application's directory as a full path: /home/{user}/{site}[/current][/{root directory}]. */
    private static function directoryOnDisk(array $site): string
    {
        $checkout = '/home/'.$site['user'].'/'.$site['name'].($site['zero_downtime_deployments'] ? '/current' : '');

        return rtrim($checkout.'/'.trim((string) $site['root_directory'], '/'), '/');
    }

    private static function repositoryUrl(?string $provider, string $repository): string
    {
        $hosts = ['github' => 'github.com', 'gitlab' => 'gitlab.com', 'bitbucket' => 'bitbucket.org'];

        return isset($hosts[$provider]) ? 'git@'.$hosts[$provider].':'.$repository.'.git' : $repository;
    }

    // ------------------------------------------------------------------
    // Domains and certificates
    // ------------------------------------------------------------------

    private function listDomains(array $p, array $body, array $query): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        return $this->many('domainRecords', array_values($site['domains']), $query, ['filters' => ['status', 'type'], 'sorts' => ['name', 'created_at']], hidden: ['certificates']);
    }

    private function createDomain(array $p, array $body): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, [
            'name' => 'required|string',
            'allow_wildcard_subdomains' => 'required|boolean',
            'www_redirect_type' => 'required|in:from-www,to-www,none',
        ]);

        if (collect($site['domains'])->contains('name', $body['name'])) {
            $this->invalid('name', 'The name has already been taken.');
        }

        $id = $this->nextId('domain');
        $this->sites[$p['site']]['domains'][$id] = [
            'id' => $id, 'name' => $body['name'], 'type' => 'alias', 'status' => 'enabled', 'www_redirect_type' => $body['www_redirect_type'],
            'allow_wildcard_subdomains' => $body['allow_wildcard_subdomains'], 'created_at' => $this->now(), 'updated_at' => $this->now(), 'certificates' => [],
        ];

        $this->machines?->server($this->servers[$site['server_id']]['ip_address'])->site($site['name'])?->alsoServes($body['name']);

        return $this->one('domainRecords', $id, ['status' => 'pending'] + Arr::except($this->sites[$p['site']]['domains'][$id], ['id', 'certificates']), status: 202);
    }

    private function showActiveCertificate(array $p): array
    {
        $domain = $this->domainOr404($p);
        $certificate = collect($domain['certificates'])->firstWhere('active', true) ?? $this->notFound();

        return $this->one('certificates', $certificate['id'], Arr::except($certificate, ['id']));
    }

    private function showCertificate(array $p): array
    {
        $certificate = $this->domainOr404($p)['certificates'][$p['id']] ?? $this->notFound();

        return $this->one('certificates', $certificate['id'], Arr::except($certificate, ['id']));
    }

    private function createCertificate(array $p, array $body): array
    {
        $domain = $this->domainOr404($p);

        $this->validate($body, ['type' => 'required|in:letsencrypt,csr,existing,clone', 'enable' => 'boolean']);

        $certificate = [
            'id' => $this->nextId('certificate'), 'type' => $body['type'], 'verification_method' => null, 'key_type' => null, 'preferred_chain' => null,
            'request_status' => 'created', 'status' => 'installed', 'active' => false, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];

        if ($body['type'] === 'clone') {
            $sourceId = $body['clone']['certificate_id'] ?? null;

            if (! is_int($sourceId)) {
                $this->invalid('clone.certificate_id', 'The clone.certificate id field is required when type is clone.');
            }

            $source = null;
            foreach ($this->sites as $other) {
                foreach ($other['domains'] as $otherDomain) {
                    if (isset($otherDomain['certificates'][$sourceId]) && ($this->crossServerCertificateClone || $other['server_id'] === $p['server'])) {
                        $source = $otherDomain['certificates'][$sourceId];
                    }
                }
            }

            if (! $source) {
                $this->invalid('clone.certificate_id', 'The selected clone.certificate id is invalid.');
            }

            // A clone is a copy of the other certificate, type included.
            $certificate = ['type' => $source['type'], 'verification_method' => $source['verification_method'], 'key_type' => $source['key_type']] + $certificate;
            $certificate['active'] = (bool) ($body['enable'] ?? false);
        } elseif ($body['type'] === 'letsencrypt') {
            $this->validate($body['letsencrypt'] ?? [], ['verification_method' => 'in:http-01,dns-01', 'key_type' => 'in:ecdsa,rsa']);

            $certificate['verification_method'] = $body['letsencrypt']['verification_method'] ?? 'http-01';
            $certificate['key_type'] = $body['letsencrypt']['key_type'] ?? 'ecdsa';
            // "enable" is ignored for Let's Encrypt: the certificate is activated once issued.
            $certificate['active'] = true;
        } else {
            throw new LogicException('FakeForge does not create "'.$body['type'].'" certificates.');
        }

        if ($certificate['active']) {
            foreach ($domain['certificates'] as $id => $existing) {
                $this->sites[$p['site']]['domains'][$p['domain']]['certificates'][$id]['active'] = false;
            }
        }

        $this->sites[$p['site']]['domains'][$p['domain']]['certificates'][$certificate['id']] = $certificate;
        $this->syncTls($p['site']);

        return $this->one('certificates', $certificate['id'], ['request_status' => 'creating', 'status' => 'installing', 'active' => false] + Arr::except($certificate, ['id']), status: 202);
    }

    private function certificateAction(array $p, array $body): array
    {
        $domain = $this->domainOr404($p);
        isset($domain['certificates'][$p['id']]) || $this->notFound();

        $this->validate($body, ['action' => 'required|in:enable,disable']);

        foreach ($domain['certificates'] as $id => $certificate) {
            $this->sites[$p['site']]['domains'][$p['domain']]['certificates'][$id]['active'] = $body['action'] === 'enable' && $id === $p['id'];
        }

        $this->syncTls($p['site']);

        return [202, null];
    }

    private function syncTls(int $siteId): void
    {
        $site = $this->sites[$siteId];

        $this->machines?->server($this->servers[$site['server_id']]['ip_address'])->site($site['name'])?->setTls($this->siteUsesHttps($site));
    }

    // ------------------------------------------------------------------
    // Environment, deployment script, deployments
    // ------------------------------------------------------------------

    private function showEnvironment(array $p): array
    {
        return $this->one('environments', $p['site'], ['content' => $this->siteOr404($p['server'], $p['site'])['env']]);
    }

    private function updateEnvironment(array $p, array $body): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, ['environment' => 'required|string', 'cache' => 'boolean', 'queues' => 'boolean', 'encryption_key' => 'nullable|string']);

        $this->sites[$p['site']]['env'] = $body['environment'];
        $this->machines?->server($this->servers[$p['server']]['ip_address'])->site($site['name'])?->writeEnv($body['environment']);

        return [202, null];
    }

    private function showScript(array $p): array
    {
        return $this->one('deploymentScripts', $p['site'], $this->siteOr404($p['server'], $p['site'])['script']);
    }

    private function updateScript(array $p, array $body): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, ['content' => 'required|string', 'auto_source' => 'nullable|boolean']);

        $this->sites[$p['site']]['script'] = [
            'content' => $body['content'],
            'auto_source' => $body['auto_source'] ?? $site['script']['auto_source'],
        ];

        return $this->one('deploymentScripts', $p['site'], $this->sites[$p['site']]['script']);
    }

    private function listDeployments(array $p, array $body, array $query): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        return $this->many('deployments', array_values($site['deployments']), $query, [
            'filters' => ['commit_hash', 'commit_message', 'commit_author'], 'sorts' => ['created_at'],
        ]);
    }

    private function createDeployment(array $p): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        if (blank($site['repository']['url'])) {
            return [400, ['message' => 'The site has no repository to deploy.']];
        }

        $outcome = array_shift($this->deploymentOutcomes) ?? 'finished';
        $id = $this->nextId('deployment');

        $deployment = [
            'id' => $id,
            'commit' => ['hash' => $this->head, 'author' => 'Dana Dev', 'message' => 'Release 42', 'branch' => $site['repository']['branch']],
            'type' => 'manual', 'status' => $outcome, 'started_at' => $this->now(), 'ended_at' => $this->now(),
            'created_at' => $this->now(), 'updated_at' => $this->now(),
            'output' => $outcome === 'finished'
                ? "Cloning into release…\nInstalling dependencies…\n   INFO  Nothing to migrate.\n"
                : "Installing dependencies…\nIn Connection.php line 825:\n  SQLSTATE[HY000]: General error while running the deployment script\n",
        ];

        $this->sites[$p['site']]['deployments'][$id] = $deployment;

        if ($outcome === 'finished') {
            $this->machines?->server($this->servers[$p['server']]['ip_address'])->site($site['name'])?->deploy($this->head);
        }

        return $this->one('deployments', $id, ['status' => 'queued'] + Arr::except($deployment, ['id', 'output']), ['site' => ['sites', $p['site']], 'initiator' => ['users', 1]], status: 202);
    }

    private function showDeploymentStatus(array $p): array
    {
        $this->siteOr404($p['server'], $p['site']);

        // Nothing is ever still deploying here: deployments finish at once.
        return $this->one('deploymentStatuses', $p['site'], ['status' => null, 'started_at' => $this->now()]);
    }

    private function showDeployment(array $p): array
    {
        $deployment = $this->siteOr404($p['server'], $p['site'])['deployments'][$p['id']] ?? $this->notFound();

        return $this->one('deployments', $p['id'], Arr::except($deployment, ['id', 'output']), ['site' => ['sites', $p['site']], 'initiator' => ['users', 1]]);
    }

    private function showDeploymentLog(array $p): array
    {
        $deployment = $this->siteOr404($p['server'], $p['site'])['deployments'][$p['id']] ?? $this->notFound();

        return $this->one('deploymentOutputs', $p['id'], ['output' => $deployment['output']]);
    }

    private function enablePushToDeploy(array $p): array
    {
        $this->siteOr404($p['server'], $p['site']);
        $this->sites[$p['site']]['quick_deploy'] = true;

        return [202, null];
    }

    private function disablePushToDeploy(array $p): array
    {
        $this->siteOr404($p['server'], $p['site']);
        $this->sites[$p['site']]['quick_deploy'] = false;

        return [202, null];
    }

    private function showDeployKey(array $p): array
    {
        return $this->one('deployKeys', $p['site'], ['key' => $this->siteOr404($p['server'], $p['site'])['deploy_key']]);
    }

    // ------------------------------------------------------------------
    // Integrations
    // ------------------------------------------------------------------

    private const INTEGRATIONS = [
        'laravel-scheduler' => ['laravelSchedulerIntegrations', 'laravel_installed'],
        'horizon' => ['horizonIntegrations', 'horizon_installed'],
        'octane' => ['octaneIntegrations', 'octane_installed'],
        'reverb' => ['reverbIntegrations', 'reverb_installed'],
        'pulse' => ['pulseIntegrations', 'pulse_installed'],
        'inertia' => ['inertiaIntegrations', 'inertia_installed'],
        'laravel-maintenance' => ['laravelMaintenanceIntegrations', 'laravel_installed'],
    ];

    private function showIntegration(array $p): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);
        [$type, $installedKey] = self::INTEGRATIONS[$p['integration']] ?? $this->noSuchIntegration($p['integration']);
        $state = $site['integrations'][$p['integration']];

        // The API document types "enabled" as a boolean for the scheduler and maintenance
        // mode, and as a string for the others.
        $attributes = match ($p['integration']) {
            'laravel-scheduler' => ['enabled' => $state['enabled'], $installedKey => true],
            'laravel-maintenance' => ['enabled' => $state['enabled'], 'status' => null, $installedKey => true],
            'octane' => ['enabled' => $state['enabled'] ? 'true' : 'false', $installedKey => $state['enabled'], 'port' => $state['port']],
            'reverb' => ['enabled' => $state['enabled'] ? 'true' : 'false', $installedKey => $state['enabled'], 'host' => $state['host'], 'port' => $state['port'], 'connections' => $state['connections']],
            'horizon' => ['enabled' => $state['enabled'] ? 'true' : 'false', $installedKey => true],
            default => ['enabled' => $state['enabled'] ? 'true' : 'false', $installedKey => $state['enabled']],
        };

        $relationships = match ($p['integration']) {
            'laravel-scheduler' => ['job' => $state['job_id'] ? ['scheduledJobs', $state['job_id']] : null],
            'laravel-maintenance' => [],
            default => ['backgroundProcess' => $state['process_id'] ? ['backgroundProcesses', $state['process_id']] : null],
        };

        return $this->one($type, $p['site'], $attributes, $relationships);
    }

    private function enableIntegration(array $p, array $body): array
    {
        $this->siteOr404($p['server'], $p['site']);
        isset(self::INTEGRATIONS[$p['integration']]) || $this->noSuchIntegration($p['integration']);

        match ($p['integration']) {
            'laravel-maintenance' => $this->validate($body, ['status' => 'required|integer|in:304,307,410,503', 'secret' => 'nullable|string', 'redirect' => 'nullable|string']),
            'octane' => $this->validate($body, ['port' => 'required|string', 'server' => 'required|in:swoole,roadrunner,frankenphp']),
            'reverb' => $this->validate($body, ['host' => 'required|string', 'port' => 'required|string', 'connections' => 'required|integer']),
            default => null,
        };

        $this->switchIntegration($p['site'], $p['integration'], true, $body);

        return [202, null];
    }

    private function disableIntegration(array $p): array
    {
        $this->siteOr404($p['server'], $p['site']);
        isset(self::INTEGRATIONS[$p['integration']]) || $this->noSuchIntegration($p['integration']);

        if ($p['integration'] === 'inertia') {
            throw new LogicException('The Forge API v2 document has no DELETE for the Inertia integration.');
        }

        $this->switchIntegration($p['site'], $p['integration'], false);

        return [202, null];
    }

    /** @param  array<string, mixed>  $options */
    public function switchIntegration(int $siteId, string $name, bool $on, array $options = []): void
    {
        $site = $this->sites[$siteId];
        $state = $site['integrations'][$name];
        $server = $this->servers[$site['server_id']];
        $app = '/home/'.$site['user'].'/'.$site['name'].($site['zero_downtime_deployments'] ? '/current' : '');
        $php = 'php'.substr($site['php_version'], 3, 1).'.'.substr($site['php_version'], 4);

        if ($state['enabled'] === $on) {
            return;
        }

        $state['enabled'] = $on;

        if ($name === 'laravel-maintenance') {
            $this->machines?->server($server['ip_address'])->site($site['name'])?->setDown($on);
        } elseif ($name === 'laravel-scheduler') {
            if ($on) {
                $id = $this->nextId('job');
                $this->jobs[$id] = [
                    'id' => $id, 'server_id' => $site['server_id'], 'site_id' => $siteId, 'name' => 'Laravel Scheduler',
                    'command' => "{$php} {$app}/artisan schedule:run", 'user' => $site['user'], 'frequency' => 'minutely', 'cron' => '* * * * *', 'status' => 'installed',
                ];
                $state['job_id'] = $id;
            } else {
                unset($this->jobs[$state['job_id']]);
                $state['job_id'] = null;
            }
        } else {
            if ($on) {
                $command = match ($name) {
                    'horizon' => 'artisan horizon',
                    'pulse' => 'artisan pulse:check',
                    'octane' => 'artisan octane:start --server='.$options['server'].' --port='.$options['port'],
                    'reverb' => 'artisan reverb:start --host='.$options['host'].' --port='.$options['port'],
                    'inertia' => 'artisan inertia:start-ssr',
                };

                $id = $this->nextId('process');
                $this->processes[$id] = [
                    'id' => $id, 'server_id' => $site['server_id'], 'site_id' => $siteId, 'name' => ucfirst($name),
                    'command' => $php.' '.$command, 'user' => $site['user'], 'directory' => $app, 'processes' => 1, 'status' => 'running', 'created_at' => $this->now(),
                ];
                $state['process_id'] = $id;

                foreach (['port', 'host', 'connections'] as $key) {
                    if (array_key_exists($key, $state)) {
                        $state[$key] = isset($options[$key]) ? (is_numeric($options[$key]) ? (int) $options[$key] : $options[$key]) : null;
                    }
                }
            } else {
                unset($this->processes[$state['process_id']]);
                $state['process_id'] = null;
            }
        }

        $this->sites[$siteId]['integrations'][$name] = $state;
    }

    private function noSuchIntegration(string $name): never
    {
        throw new LogicException("The Forge API v2 document has no integration named \"{$name}\".");
    }

    // ------------------------------------------------------------------
    // Cron entries
    // ------------------------------------------------------------------

    private function listSiteJobs(array $p, array $body, array $query): array
    {
        $this->siteOr404($p['server'], $p['site']);

        return $this->many('scheduledJobs', $this->jobsOf($p['site'])->map($this->jobAttributes(...))->all(), $query, ['filters' => ['status', 'user'], 'sorts' => ['created_at']]);
    }

    private function listServerJobs(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        // Every cron entry on the server, whether or not it belongs to a site.
        return $this->many('scheduledJobs', collect($this->jobs)->where('server_id', $p['server'])->map($this->jobAttributes(...))->values()->all(), $query, ['filters' => ['status', 'user'], 'sorts' => ['created_at']]);
    }

    private function createSiteJob(array $p, array $body): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, [
            'name' => 'nullable|string',
            'command' => 'required|string',
            'user' => 'required|string',
            'frequency' => 'required|in:minutely,hourly,nightly,weekly,monthly,reboot,custom',
            'cron' => 'nullable|string',
            'heartbeat' => 'nullable|boolean',
            'grace_period' => 'integer|in:1,2,5,10,30,60',
        ]);

        if ($body['frequency'] === 'custom' && ! preg_match('/^(\S+\s+){4}\S+$/', trim((string) ($body['cron'] ?? '')))) {
            $this->invalid('cron', 'The cron field is required when frequency is custom.');
        }

        if (! in_array($body['user'], $this->unixUsers($p['server']), true)) {
            $this->invalid('user', 'The selected user is invalid.');
        }

        $crons = ['minutely' => '* * * * *', 'hourly' => '0 * * * *', 'nightly' => '0 0 * * *', 'weekly' => '0 0 * * 0', 'monthly' => '0 0 1 * *', 'reboot' => '@reboot'];

        $id = $this->nextId('job');
        $this->jobs[$id] = [
            'id' => $id, 'server_id' => $site['server_id'], 'site_id' => $p['site'], 'name' => $body['name'] ?? null,
            'command' => $body['command'], 'user' => $body['user'], 'frequency' => $body['frequency'],
            'cron' => $crons[$body['frequency']] ?? trim($body['cron']), 'status' => 'installed',
        ];

        return $this->one('scheduledJobs', $id, ['status' => 'installing'] + Arr::except($this->jobAttributes($this->jobs[$id]), ['id']), status: 202);
    }

    private function deleteSiteJob(array $p): array
    {
        $this->siteOr404($p['server'], $p['site']);
        $job = $this->jobs[$p['id']] ?? null;

        if (! $job || $job['site_id'] !== $p['site']) {
            $this->notFound();
        }

        unset($this->jobs[$p['id']]);

        // Removing the scheduler's own entry switches the integration off.
        if ($this->sites[$p['site']]['integrations']['laravel-scheduler']['job_id'] === $p['id']) {
            $this->sites[$p['site']]['integrations']['laravel-scheduler'] = ['enabled' => false, 'job_id' => null];
        }

        return [202, null];
    }

    /** @return array<string, mixed> */
    private function jobAttributes(array $job): array
    {
        return [
            'id' => $job['id'], 'name' => $job['name'], 'command' => $job['command'], 'status' => $job['status'], 'user' => $job['user'],
            'frequency' => $job['frequency'], 'cron' => $job['cron'], 'next_run_time' => '2026-12-07T00:00:00.000000Z',
            'created_at' => '2026-11-01T09:00:00.000000Z', 'updated_at' => '2026-11-01T09:00:00.000000Z',
        ];
    }

    // ------------------------------------------------------------------
    // Background processes
    // ------------------------------------------------------------------

    private function listProcesses(array $p, array $body, array $query): array
    {
        $this->serverOr404($p['server']);

        return $this->many('backgroundProcesses', collect($this->processes)->where('server_id', $p['server'])->values()->all(), $query, [
            'filters' => ['user', 'site_id', 'directory'], 'sorts' => ['user'],
        ], hidden: ['server_id', 'site_id', 'name', 'startsecs', 'stopwaitsecs', 'stopsignal']);
    }

    private function showProcess(array $p): array
    {
        return $this->one('backgroundProcesses', $p['id'], $this->processAttributes($this->processOr404($p['server'], $p['id'])));
    }

    private function createProcess(array $p, array $body): array
    {
        $this->serverOr404($p['server']);

        // The API description lists only root and forge. Whether the real Forge also takes
        // an isolated site's own user is not known: both are modelled.
        $users = ['root', 'forge'];

        if ($this->processesMayRunAsSiteUser && isset($body['site_id'], $this->sites[$body['site_id']]['user'])) {
            $users[] = $this->sites[$body['site_id']]['user'];
        }

        $this->validate($body, [
            'name' => 'required|string',
            'site_id' => 'integer',
            'command' => 'required|string',
            'user' => 'required|in:'.implode(',', array_unique($users)),
            'directory' => 'nullable|string',
            'processes' => 'required|integer',
            'startsecs' => 'integer',
            'stopwaitsecs' => 'integer',
            'stopsignal' => 'nullable|string',
        ]);

        if (isset($body['site_id']) && (($this->sites[$body['site_id']]['server_id'] ?? null) !== $p['server'])) {
            $this->invalid('site_id', 'The selected site id is invalid.');
        }

        if ($body['processes'] < 1) {
            $this->invalid('processes', 'The processes field must be at least 1.');
        }

        $id = $this->nextId('process');
        $this->processes[$id] = [
            'id' => $id, 'server_id' => $p['server'], 'site_id' => $body['site_id'] ?? null, 'name' => $body['name'],
            'command' => $body['command'], 'user' => $body['user'], 'directory' => $body['directory'] ?? null,
            'processes' => $body['processes'], 'status' => 'running', 'created_at' => $this->now(),
            'startsecs' => $body['startsecs'] ?? null, 'stopwaitsecs' => $body['stopwaitsecs'] ?? null, 'stopsignal' => $body['stopsignal'] ?? null,
        ];

        return $this->one('backgroundProcesses', $id, ['status' => 'installing'] + $this->processAttributes($this->processes[$id]), status: 202);
    }

    private function deleteProcess(array $p): array
    {
        $process = $this->processOr404($p['server'], $p['id']);

        unset($this->processes[$p['id']]);

        // A process that belonged to an integration takes the integration with it.
        if ($process['site_id'] && isset($this->sites[$process['site_id']])) {
            foreach ($this->sites[$process['site_id']]['integrations'] as $name => $state) {
                if (($state['process_id'] ?? null) === $p['id']) {
                    $this->sites[$process['site_id']]['integrations'][$name]['enabled'] = false;
                    $this->sites[$process['site_id']]['integrations'][$name]['process_id'] = null;
                }
            }
        }

        return [202, null];
    }

    private function processAction(array $p, array $body): array
    {
        $this->processOr404($p['server'], $p['id']);

        $this->validate($body, ['action' => 'required|in:restart,stop,start,empty-log']);

        if ($body['action'] !== 'empty-log') {
            $this->processes[$p['id']]['status'] = $body['action'] === 'stop' ? 'stopped' : 'running';
        }

        return [202, null];
    }

    /** @return array<string, mixed> */
    private function processAttributes(array $process): array
    {
        return Arr::only($process, ['command', 'user', 'directory', 'processes', 'status', 'created_at']);
    }

    // ------------------------------------------------------------------
    // The rest of a site
    // ------------------------------------------------------------------

    private function listRedirectRules(array $p, array $body, array $query): array
    {
        return $this->many('redirect-rules', array_values($this->siteOr404($p['server'], $p['site'])['redirect_rules']), $query, ['filters' => ['from', 'to', 'type', 'status'], 'sorts' => ['created_at']]);
    }

    private function createRedirectRule(array $p, array $body): array
    {
        $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, ['from' => 'required|string', 'to' => 'required|string', 'type' => 'required|in:redirect,permanent']);

        $id = $this->nextId('redirect');
        $this->sites[$p['site']]['redirect_rules'][$id] = [
            'id' => $id, 'from' => $body['from'], 'to' => $body['to'], 'type' => $body['type'], 'status' => 'installed',
            'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];

        return [202, null];
    }

    private function listSecurityRules(array $p, array $body, array $query): array
    {
        return $this->many('securityRules', array_values($this->siteOr404($p['server'], $p['site'])['security_rules']), $query, ['filters' => ['path', 'status']]);
    }

    private function listWebhooks(array $p, array $body, array $query): array
    {
        return $this->many('deploymentWebhooks', array_values($this->siteOr404($p['server'], $p['site'])['webhooks']), $query, ['sorts' => ['created_at']]);
    }

    private function createWebhook(array $p, array $body): array
    {
        $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, ['url' => 'required|string']);

        $id = $this->nextId('webhook');
        $this->sites[$p['site']]['webhooks'][$id] = ['id' => $id, 'url' => $body['url'], 'created_at' => $this->now(), 'updated_at' => $this->now()];

        return [202, null];
    }

    private function deleteWebhook(array $p): array
    {
        isset($this->siteOr404($p['server'], $p['site'])['webhooks'][$p['id']]) || $this->notFound();

        unset($this->sites[$p['site']]['webhooks'][$p['id']]);

        return [202, null];
    }

    private function listHeartbeats(array $p, array $body, array $query): array
    {
        return $this->many('heartbeats', array_values($this->siteOr404($p['server'], $p['site'])['heartbeats']), $query, []);
    }

    private function createHeartbeat(array $p, array $body): array
    {
        $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, [
            'name' => 'required|string',
            'grace_period' => 'required|integer|in:1,2,5,10,30,60',
            'frequency' => 'required|integer|in:1,5,10,30,60,1440,10080,312480,-1',
            'custom_frequency' => 'string',
        ]);

        $id = $this->nextId('heartbeat');
        $this->sites[$p['site']]['heartbeats'][$id] = [
            'id' => $id, 'name' => $body['name'], 'status' => null, 'grace_period' => $body['grace_period'], 'frequency' => $body['frequency'],
            'custom_frequency' => $body['custom_frequency'] ?? null, 'ping_url' => 'https://forge.laravel.com/api/heartbeat/ping/hb'.$id,
        ];

        return $this->one('heartbeats', $id, Arr::except($this->sites[$p['site']]['heartbeats'][$id], ['id']));
    }

    private function deleteHeartbeat(array $p): array
    {
        isset($this->siteOr404($p['server'], $p['site'])['heartbeats'][$p['id']]) || $this->notFound();

        unset($this->sites[$p['site']]['heartbeats'][$p['id']]);

        return [202, null];
    }

    private function listComposerCredentials(array $p): array
    {
        return $this->pageNumbered('composerCredentials', $this->siteOr404($p['server'], $p['site'])['composer_credentials']);
    }

    private function createComposerCredential(array $p, array $body): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, ['repository' => 'required|string', 'username' => 'required|string', 'password' => 'required|string']);

        if (collect($site['composer_credentials'])->contains('repository', $body['repository'])) {
            $this->invalid('repository', 'The repository has already been taken.');
        }

        $this->sites[$p['site']]['composer_credentials'][] = ['id' => $body['repository']] + Arr::only($body, ['repository', 'username', 'password']);

        return [202, null];
    }

    private function listNpmCredentials(array $p): array
    {
        return $this->pageNumbered('npmCredentials', $this->siteOr404($p['server'], $p['site'])['npm_credentials']);
    }

    private function createNpmCredential(array $p, array $body): array
    {
        $site = $this->siteOr404($p['server'], $p['site']);

        $this->validate($body, ['registry' => 'required|string', 'token' => 'required|string', 'scopes' => 'nullable|array']);

        if (collect($site['npm_credentials'])->contains('registry', $body['registry'])) {
            $this->invalid('registry', 'The registry has already been taken.');
        }

        $this->sites[$p['site']]['npm_credentials'][] = ['id' => $body['registry'], 'registry' => $body['registry'], 'token' => $body['token'], 'scopes' => $body['scopes'] ?? []];

        return [202, null];
    }

    private function showHealthcheck(array $p): array
    {
        return $this->one('healthcheckEndpoints', $p['site'], ['healthcheck_endpoint' => $this->siteOr404($p['server'], $p['site'])['healthcheck']]);
    }

    private function updateHealthcheck(array $p, array $body): array
    {
        $this->siteOr404($p['server'], $p['site']);

        $endpoint = $body['healthcheck_endpoint'] ?? null;

        if ($endpoint !== null && ! (is_string($endpoint) && filter_var($endpoint, FILTER_VALIDATE_URL))) {
            $this->invalid('healthcheck_endpoint', 'The healthcheck endpoint field must be a valid URL.');
        }

        $this->sites[$p['site']]['healthcheck'] = $endpoint;

        return [204, null];
    }

    private function showNginx(array $p): array
    {
        return $this->one('nginxConfigs', $p['site'], ['content' => $this->siteOr404($p['server'], $p['site'])['nginx']]);
    }

    // ------------------------------------------------------------------
    // JSON:API
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{0: string, 1: int}|array<int, array{0: string, 1: int}>|null>  $relationships
     * @return array{0: int, 1: array}
     */
    private function one(string $type, int|string $id, array $attributes, array $relationships = [], int $status = 200): array
    {
        return [$status, ['data' => $this->resource($type, $id, $attributes, $relationships)]];
    }

    /** @return array<string, mixed> */
    private function resource(string $type, int|string $id, array $attributes, array $relationships = []): array
    {
        $resource = [
            'id' => (string) $id,
            'type' => $type,
            'attributes' => $attributes,
            'links' => ['self' => ['href' => $this->baseUrl.'/'.$type.'/'.$id]],
        ];

        foreach ($relationships as $name => $related) {
            $resource['relationships'][$name]['data'] = match (true) {
                $related === null => null,
                $related === [] => [],
                is_array($related[0]) => array_map(fn (array $one) => ['type' => $one[0], 'id' => (string) $one[1]], $related),
                default => ['type' => $related[0], 'id' => (string) $related[1]],
            };
        }

        return $resource;
    }

    /**
     * A cursor-paginated list, after applying the filters and sorts the
     * endpoint allows. Anything else in the query is refused with a 400,
     * as Forge does.
     *
     * @param  array<int, array<string, mixed>>  $items  each with an "id"
     * @param  array{filters?: array<int, string>, sorts?: array<int, string>}  $allowed
     * @param  array<int, string>  $hidden  keys that are state of the fake, not attributes
     * @return array{0: int, 1: array}
     */
    private function many(string $type, array $items, array $query, array $allowed, array $hidden = []): array
    {
        $unknown = array_diff(array_keys($query), ['page', 'filter', 'sort', 'include']);

        if ($unknown !== []) {
            throw new FakeForgeAbort(400, ['message' => 'Unknown query parameter(s): '.implode(', ', $unknown).'.']);
        }

        foreach ((array) ($query['filter'] ?? []) as $key => $value) {
            if (! in_array($key, $allowed['filters'] ?? [], true)) {
                throw new FakeForgeAbort(400, ['message' => "Requested filter(s) `{$key}` are not allowed. Allowed filter(s) are `".implode(', ', $allowed['filters'] ?? []).'`.']);
            }

            // Text filters match part of the value; ids, statuses and the like match exactly.
            $partial = in_array($key, ['name', 'from', 'to', 'path', 'directory', 'commit_hash', 'commit_message', 'commit_author'], true);

            $items = array_values(array_filter($items, function (array $item) use ($key, $value, $partial) {
                $actual = $key === 'commit_hash' ? ($item['commit']['hash'] ?? null) : ($item[$key] ?? null);

                return $partial ? str_contains(strtolower((string) $actual), strtolower((string) $value)) : (string) $actual === (string) $value;
            }));
        }

        foreach (array_reverse(array_filter(explode(',', implode(',', (array) ($query['sort'] ?? []))))) as $sort) {
            $key = ltrim($sort, '-');

            if (! in_array($key, $allowed['sorts'] ?? [], true)) {
                throw new FakeForgeAbort(400, ['message' => "Requested sort(s) `{$key}` is not allowed. Allowed sort(s) are `".implode(', ', $allowed['sorts'] ?? []).'`.']);
            }

            // Ties keep creation order (ids rise), in the direction asked for.
            usort($items, fn (array $a, array $b) => [$a[$key] ?? null, $a['id']] <=> [$b[$key] ?? null, $b['id']]);

            if (str_starts_with($sort, '-')) {
                $items = array_reverse($items);
            }
        }

        $size = max(1, (int) ($query['page']['size'] ?? 30));
        $offset = isset($query['page']['cursor']) ? (int) base64_decode((string) $query['page']['cursor']) : 0;
        $page = array_slice($items, $offset, $size);
        $next = $offset + $size < count($items) ? base64_encode((string) ($offset + $size)) : null;

        return [200, [
            'data' => array_map(
                fn (array $item) => $this->resource($type, $item['id'], Arr::except($item, ['_rel', ...$hidden, ...($type === 'servers' ? [] : ['id'])]), $item['_rel'] ?? []),
                $page,
            ),
            'links' => ['first' => null, 'last' => null, 'prev' => null, 'next' => $next ? $this->baseUrl.'?page[cursor]='.$next : null],
            'meta' => ['path' => $this->baseUrl, 'per_page' => $size, 'next_cursor' => $next, 'prev_cursor' => null],
        ]];
    }

    /** The two credential lists are paginated by page number instead. */
    private function pageNumbered(string $type, array $items): array
    {
        return [200, [
            'data' => array_map(fn (array $item) => $this->resource($type, $item['id'], Arr::except($item, ['id'])), array_values($items)),
            'links' => ['first' => $this->baseUrl.'?page=1', 'last' => null, 'prev' => null, 'next' => null],
            'meta' => ['current_page' => 1, 'from' => $items === [] ? null : 1, 'path' => $this->baseUrl, 'per_page' => 30, 'to' => $items === [] ? null : count($items)],
        ]];
    }

    // ------------------------------------------------------------------
    // Lookups and errors
    // ------------------------------------------------------------------

    private function serverOr404(int $id): array
    {
        return $this->servers[$id] ?? $this->notFound();
    }

    /** A site is only reachable under the server it lives on. */
    private function siteOr404(int $server, int $id): array
    {
        $site = $this->sites[$id] ?? null;

        return $site && $site['server_id'] === $server ? $site : $this->notFound();
    }

    private function domainOr404(array $p): array
    {
        return $this->siteOr404($p['server'], $p['site'])['domains'][$p['domain']] ?? $this->notFound();
    }

    private function databaseOr404(int $server, int $id): array
    {
        $database = $this->databases[$id] ?? null;

        return $database && $database['server_id'] === $server ? $database : $this->notFound();
    }

    private function databaseUserOr404(int $server, int $id): array
    {
        $user = $this->databaseUsers[$id] ?? null;

        return $user && $user['server_id'] === $server ? $user : $this->notFound();
    }

    private function processOr404(int $server, int $id): array
    {
        $process = $this->processes[$id] ?? null;

        return $process && $process['server_id'] === $server ? $process : $this->notFound();
    }

    private function notFound(): never
    {
        throw new FakeForgeAbort(404, ['message' => 'Not found.']);
    }

    private function invalid(string $field, string $message): never
    {
        throw new FakeForgeAbort(422, ['message' => $message, 'errors' => [$field => [$message]]]);
    }

    /**
     * A small subset of Laravel's validation rules, enough to hold requests
     * to the types and enums of the API document. Unknown fields are refused
     * too: a misspelt field would otherwise be silently ignored.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $rules
     */
    private function validate(array $body, array $rules): void
    {
        $nested = ['letsencrypt', 'existing', 'csr', 'clone'];

        foreach (array_keys($body) as $field) {
            if (! isset($rules[$field]) && ! in_array($field, $nested, true)) {
                $this->invalid((string) $field, "The {$field} field is not part of this request in the Forge API.");
            }
        }

        foreach ($rules as $field => $rule) {
            $rule = explode('|', $rule);
            $present = array_key_exists($field, $body);
            $value = $body[$field] ?? null;

            if (in_array('required', $rule, true) && (! $present || $value === null || $value === '')) {
                $this->invalid($field, "The {$field} field is required.");
            }

            if (! $present || ($value === null && in_array('nullable', $rule, true))) {
                continue;
            }

            foreach ($rule as $constraint) {
                $ok = match (true) {
                    $constraint === 'string' => is_string($value),
                    $constraint === 'boolean' => is_bool($value),
                    $constraint === 'integer' => is_int($value),
                    $constraint === 'array' => is_array($value),
                    str_starts_with($constraint, 'in:') => in_array(is_int($value) ? (string) $value : $value, explode(',', substr($constraint, 3)), true),
                    default => true,
                };

                if (! $ok) {
                    $this->invalid($field, "The {$field} field is invalid (".(is_scalar($value) ? var_export($value, true) : gettype($value))." does not satisfy {$constraint}).");
                }
            }
        }
    }

    private function nextId(string $kind): int
    {
        return $this->sequences[$kind]++;
    }

    private function now(): string
    {
        return now()->format('Y-m-d\TH:i:s.u\Z');
    }
}

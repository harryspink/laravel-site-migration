<?php

namespace Tests\Support;

use App\Enums\MigrationStatus;
use App\Models\SiteMigration;
use App\Models\User;

/** Ready-made data for tests that do not talk to a (fake) Forge at all. */
class Fixtures
{
    public const DOMAIN = 'shop.example.com';

    public const DB_PASSWORD = 'old-secret-password';

    public const STRIPE_SECRET = 'sk_live_abcdef123456';

    public const SOURCE_IP = '203.0.113.10';

    public const TARGET_IP = '203.0.113.20';

    /**
     * What SnapshotBuilder would return for a typical site.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function snapshot(array $overrides = []): array
    {
        return array_replace_recursive([
            'taken_at' => now()->toIso8601String(),
            'server' => [
                'id' => 1, 'name' => 'old-server', 'ip_address' => self::SOURCE_IP, 'private_ip_address' => '10.0.0.10',
                'php_version' => 'php84', 'database_type' => 'mysql8', 'timezone' => 'UTC', 'ssh_port' => 22, 'is_ready' => true,
            ],
            'php_versions' => ['8.4'],
            'site' => [
                'id' => 11, 'name' => self::DOMAIN, 'app_type' => 'Laravel', 'status' => 'installed', 'php_version' => 'php84',
                'web_directory' => '/public', 'root_directory' => '/', 'isolated' => false, 'user' => 'forge',
                'zero_downtime_deployments' => false, 'quick_deploy' => true, 'https' => true,
                'repository' => ['provider' => 'github', 'url' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'status' => 'installed'],
                'deployment_url' => 'https://forge.laravel.com/servers/1/sites/11/deploy/http?token=abc',
            ],
            'paths' => ['user' => 'forge', 'root' => '/home/forge/'.self::DOMAIN, 'app' => '/home/forge/'.self::DOMAIN, 'php' => 'php8.4'],
            'domains' => [
                ['id' => 101, 'name' => self::DOMAIN, 'type' => 'primary', 'www_redirect_type' => 'none', 'allow_wildcard_subdomains' => false],
                ['id' => 102, 'name' => 'www.'.self::DOMAIN, 'type' => 'alias', 'www_redirect_type' => 'none', 'allow_wildcard_subdomains' => false],
            ],
            'certificates' => [101 => ['id' => 501, 'type' => 'letsencrypt', 'status' => 'installed', 'active' => true], 102 => null],
            'env' => implode("\n", [
                'APP_NAME=Shop',
                'APP_KEY=base64:abcdefghijklmnopqrstuvwxyz012345',
                'DB_CONNECTION=mysql',
                'DB_HOST=127.0.0.1',
                'DB_PORT=3306',
                'DB_DATABASE=shop',
                'DB_USERNAME=forge',
                'DB_PASSWORD='.self::DB_PASSWORD,
                'STRIPE_SECRET='.self::STRIPE_SECRET,
            ])."\n",
            'deployment_script' => ['content' => "cd /home/forge/shop.example.com\ngit pull origin \$FORGE_SITE_BRANCH\n\$FORGE_COMPOSER install --no-dev\n\$FORGE_PHP artisan migrate --force\n"],
            'integrations' => [
                'scheduler' => ['enabled' => true, 'installed' => true, 'process_id' => null, 'job_id' => 301],
                'horizon' => ['enabled' => true, 'installed' => true, 'process_id' => 401, 'job_id' => null],
                'octane' => ['enabled' => false, 'installed' => false, 'process_id' => null, 'job_id' => null],
                'reverb' => ['enabled' => false, 'installed' => false, 'process_id' => null, 'job_id' => null],
                'pulse' => ['enabled' => false, 'installed' => false, 'process_id' => null, 'job_id' => null],
                'inertia' => ['enabled' => false, 'installed' => false, 'process_id' => null, 'job_id' => null],
                'maintenance' => ['enabled' => false, 'installed' => true, 'process_id' => null, 'job_id' => null],
            ],
            'scheduled_jobs' => [
                ['id' => 302, 'command' => 'php8.4 /home/forge/shop.example.com/artisan reports:send', 'user' => 'forge', 'frequency' => 'nightly', 'cron' => '0 0 * * *'],
            ],
            'background_processes' => [
                ['id' => 402, 'command' => 'php8.4 artisan queue:work --queue=mail', 'user' => 'forge', 'directory' => '/home/forge/shop.example.com', 'processes' => 1, 'status' => 'installed'],
            ],
            'related' => ['jobs' => [], 'processes' => []],
            'redirect_rules' => [],
            'security_rules' => [['id' => 601, 'name' => 'Staff', 'path' => 'admin']],
            'webhooks' => [],
            'heartbeats' => [],
            'composer_credentials' => [],
            'npm_credentials' => [],
            'healthcheck' => null,
            'deploy_key' => null,
            'latest_deployment' => ['id' => 701, 'status' => 'finished', 'commit' => ['hash' => str_repeat('a', 40)]],
            'nginx' => '',
        ], $overrides);
    }

    /**
     * Preflight results as PrepareMigration stores them.
     *
     * @return array<string, mixed>
     */
    public static function preflight(bool $servers = true, array $extraChecks = []): array
    {
        return [
            'status' => 'ready',
            'error' => null,
            'requested_at' => now()->toIso8601String(),
            'checked_at' => now()->toIso8601String(),
            'api' => [
                ['key' => 'target.php', 'level' => 'ok', 'title' => 'PHP 8.4 is installed on the new server', 'detail' => ''],
                ['key' => 'dns.ttl', 'level' => 'warn', 'title' => 'The DNS TTL is 3600s', 'detail' => 'Lower it before the final cutover.'],
                ...$extraChecks,
            ],
            'servers' => $servers ? [
                'status' => 'done',
                'checks' => [['key' => 'ssh', 'level' => 'ok', 'title' => 'SSH works to both servers', 'detail' => '']],
                'untracked_files' => ['storage/oauth-private.key', 'storage/oauth-public.key', 'storage/app/uploads/a.jpg'],
                'app' => ['laravel' => '13.0.0'],
                'checked_at' => now()->toIso8601String(),
            ] : [],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    public static function migration(array $attributes = []): SiteMigration
    {
        return SiteMigration::create([
            'user_id' => User::factory()->create()->id,
            'status' => MigrationStatus::Draft,
            'domain' => self::DOMAIN,
            'source_server_id' => 1,
            'source_server_name' => 'old-server',
            'source_site_id' => 11,
            'target_server_id' => 2,
            'target_server_name' => 'new-server',
            'options' => ['source_ip' => self::SOURCE_IP, 'target_ip' => self::TARGET_IP, 'database' => ['name' => 'shop', 'user' => 'shop']],
            'snapshot' => self::snapshot(),
            'preflight' => self::preflight(),
            ...$attributes,
        ]);
    }

    /**
     * A JSON:API list response as Forge sends it.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public static function jsonApiList(string $type, array $items): array
    {
        return [
            'data' => array_map(fn (array $item) => [
                'id' => (string) $item['id'],
                'type' => $type,
                'attributes' => collect($item)->except('id')->all(),
            ], $items),
            'meta' => ['next_cursor' => null],
        ];
    }
}

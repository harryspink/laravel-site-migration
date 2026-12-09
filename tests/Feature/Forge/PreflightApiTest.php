<?php

use App\Migration\Preflight;
use App\Migration\SiteProbe;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Fixtures;

/**
 * A new server as Forge would describe it, with switches for what is on it.
 *
 * @param  array<string, mixed>  $world
 */
function targetServer(array $world = []): void
{
    $world = array_replace([
        'server' => ['id' => 2, 'name' => 'new-server', 'ip_address' => Fixtures::TARGET_IP, 'php_version' => 'php84', 'database_type' => 'mysql8', 'timezone' => 'UTC', 'is_ready' => true],
        'php' => [['id' => 1, 'version' => 'php84'], ['id' => 2, 'version' => 'php83']],
        'sites' => [['id' => 21, 'name' => 'other.example.com', 'aliases' => []]],
        'databases' => [['id' => 31, 'name' => 'forge']],
        'users' => [['id' => 41, 'name' => 'forge']],
    ], $world);

    Http::fake(function (Request $request) use ($world) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/servers/2') => Http::response(['data' => ['id' => '2', 'type' => 'servers', 'attributes' => collect($world['server'])->except('id')->all()]]),
            str_ends_with($path, '/servers/2/php/versions') => Http::response(Fixtures::jsonApiList('php-versions', $world['php'])),
            str_ends_with($path, '/servers/2/sites') => Http::response(Fixtures::jsonApiList('sites', $world['sites'])),
            str_ends_with($path, '/servers/2/database/schemas') => Http::response(Fixtures::jsonApiList('databases', $world['databases'])),
            str_ends_with($path, '/servers/2/database/users') => Http::response(Fixtures::jsonApiList('database-users', $world['users'])),
            default => Http::response(['message' => 'Not found.'], 404),
        };
    });
}

/** @param  array<int, array{ip: string, ttl: int}>  $records */
function dnsAnswers(array $records): void
{
    app()->instance(SiteProbe::class, new class($records) extends SiteProbe
    {
        public function __construct(private array $records) {}

        public function dns(string $host): array
        {
            return $this->records;
        }
    });
}

/** @return array<string, string> level by check key */
function preflightLevels(array $snapshot, array $database = ['name' => 'shop', 'user' => 'shop'], int $target = 2): array
{
    return collect(app(Preflight::class)->api($snapshot, $target, $database))->pluck('level', 'key')->all();
}

beforeEach(fn () => dnsAnswers([['ip' => Fixtures::SOURCE_IP, 'ttl' => 300]]));

it('passes a typical site with nothing blocking, and changes nothing on Forge', function () {
    targetServer();

    $levels = preflightLevels(Fixtures::snapshot());

    expect($levels)->not->toContain('block')
        ->and($levels['target.php'])->toBe('ok')
        ->and($levels['target.engine'])->toBe('ok')
        ->and($levels['target.domain'])->toBe('ok')
        ->and($levels['dns'])->toBe('ok');

    Http::assertSent(fn (Request $request) => $request->method() === 'GET');
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('does not rule a site out when Forge cannot say what it is', function (?string $type) {
    targetServer();

    expect(preflightLevels(Fixtures::snapshot(['site' => ['app_type' => $type]])))->not->toHaveKey('site.type');
})->with(['Custom', 'PHP', 'Laravel', null]);

it('accepts a site described the way the real API describes one', function () {
    targetServer(['php' => [['id' => 1, 'version' => 'php85']]]);

    // Field for field what Forge answered for a real site in December 2026; only the names are changed.
    $levels = preflightLevels(Fixtures::snapshot(['php_versions' => ['8.5'], 'site' => [
        'app_type' => 'Custom',
        'php_version' => 'PHP 8.5',
        'web_directory' => '/home/forge/'.Fixtures::DOMAIN.'/current/public',
        'root_directory' => '/home/forge/'.Fixtures::DOMAIN.'/current',
        'zero_downtime_deployments' => true,
        'shared_paths' => ['storage' => 'storage'],
        'aliases' => null,
        'repository' => ['provider' => 'GitHub', 'url' => 'https://github.com/acme/shop', 'branch' => 'main', 'status' => 'installed'],
    ]]));

    expect($levels)->not->toContain('block')
        ->and($levels)->not->toHaveKey('site.provider')
        ->and($levels['target.php'])->toBe('ok');
});

it('blocks what cannot be migrated', function (array $snapshot, string $key) {
    targetServer();

    expect(preflightLevels(Fixtures::snapshot($snapshot))[$key] ?? null)->toBe('block');
})->with([
    'not Laravel' => [['site' => ['app_type' => 'Static HTML']], 'site.type'],
    'no repository' => [['site' => ['repository' => ['url' => null]]], 'site.repository'],
    'a repository provider the tool does not know' => [['site' => ['repository' => ['provider' => 'Codeberg']]], 'site.provider'],
    'Envoyer' => [['site' => ['uses_envoyer' => true]], 'site.envoyer'],
    'still installing' => [['site' => ['status' => 'installing']], 'site.status'],
    'PHP not on the new server' => [['site' => ['php_version' => 'php81']], 'target.php'],
    'old server is not MySQL' => [['server' => ['database_type' => 'postgres']], 'target.engine'],
    'database URL in .env' => [['env' => "DB_DATABASE=shop\nDB_USERNAME=forge\nDB_URL=mysql://u:p@h/db\n"], 'env.url'],
    'database on another host' => [['env' => "DB_HOST=db.internal\nDB_DATABASE=shop\nDB_USERNAME=forge\n"], 'env.host'],
    'not MySQL in .env' => [['env' => "DB_CONNECTION=pgsql\nDB_DATABASE=shop\nDB_USERNAME=forge\n"], 'env.connection'],
    'no database in .env' => [['env' => "APP_NAME=Shop\n"], 'env.credentials'],
]);

it('blocks when the new server already has something with the same name', function (array $world, string $key) {
    targetServer($world);

    expect(preflightLevels(Fixtures::snapshot())[$key] ?? null)->toBe('block');
})->with([
    'the domain' => [['sites' => [['id' => 21, 'name' => Fixtures::DOMAIN, 'aliases' => []]]], 'target.domain'],
    'an alias as another site\'s name' => [['sites' => [['id' => 21, 'name' => 'www.'.Fixtures::DOMAIN, 'aliases' => []]]], 'target.domain'],
    'the domain as another site\'s alias' => [['sites' => [['id' => 21, 'name' => 'x.example.com', 'aliases' => [Fixtures::DOMAIN]]]], 'target.domain'],
    'the database' => [['databases' => [['id' => 31, 'name' => 'shop']]], 'target.database'],
    'the database user' => [['users' => [['id' => 41, 'name' => 'shop']]], 'target.database_user'],
    'not ready' => [['server' => ['id' => 2, 'name' => 'new-server', 'ip_address' => Fixtures::TARGET_IP, 'database_type' => 'mysql8', 'is_ready' => false]], 'target.ready'],
    'no MySQL' => [['server' => ['id' => 2, 'name' => 'new-server', 'ip_address' => Fixtures::TARGET_IP, 'database_type' => '', 'is_ready' => true]], 'target.engine'],
]);

it('accepts the database being reached through the old server\'s own address', function (string $host) {
    targetServer();

    $levels = preflightLevels(Fixtures::snapshot(['env' => "DB_HOST={$host}\nDB_DATABASE=shop\nDB_USERNAME=forge\n"]));

    expect($levels)->not->toHaveKey('env.host');
})->with(['127.0.0.1', 'localhost', Fixtures::SOURCE_IP, '10.0.0.10']);

it('warns about things a person should look at', function (array $snapshot, string $key) {
    targetServer();

    expect(preflightLevels(Fixtures::snapshot($snapshot))[$key] ?? null)->toBe('warn');
})->with([
    'already in maintenance' => [['integrations' => ['maintenance' => ['enabled' => true]]], 'site.maintenance'],
    '.env names the old IP' => [['env' => "DB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_USERNAME=forge\nREDIS_HOST=".Fixtures::SOURCE_IP."\n"], 'env.source_ip'],
    'site calls itself' => [['env' => "DB_DATABASE=shop\nDB_USERNAME=forge\nSESSION_DOMAIN_HOST=".Fixtures::DOMAIN."\n"], 'env.hostname'],
    'second database' => [['env' => "DB_DATABASE=shop\nDB_USERNAME=forge\nDB_REPORTING_DATABASE=reports\n"], 'env.extra'],
    'deploy key' => [['deploy_key' => 'ssh-ed25519 AAAA old'], 'site.deploy_key'],
    'timezone' => [['server' => ['timezone' => 'Europe/London']], 'target.timezone'],
    'server-level cron entry' => [['related' => ['jobs' => [['id' => 9, 'command' => 'php /home/forge/shop.example.com/artisan x']]]], 'site.related'],
    'script does more' => [['deployment_script' => ['content' => "cd /home/forge/shop.example.com\ngit pull origin main\ncurl -X POST https://hooks.example.com/deployed\n"]], 'script.lines'],
    'processes of an isolated site' => [['background_processes' => [['id' => 5, 'command' => 'php8.4 artisan queue:work', 'user' => 'acme', 'directory' => '/home/acme/shop.example.com', 'processes' => 1]]], 'site.process_user'],
    'script names a daemon' => [['deployment_script' => ['content' => "sudo -S supervisorctl restart daemon-123456:*\n"]], 'script.daemons'],
]);

it('does not flag an ordinary deployment script', function () {
    targetServer();

    $script = implode("\n", [
        'cd /home/forge/shop.example.com',
        'git pull origin $FORGE_SITE_BRANCH',
        '',
        '$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader',
        'npm ci',
        'npm run build',
        '( flock -w 10 9 || exit 1',
        "    echo 'Restarting FPM...'; sudo -S service \$FORGE_PHP_FPM reload ) 9>/tmp/fpmlock",
        'if [ -f artisan ]; then',
        '    $FORGE_PHP artisan migrate --force',
        '    $FORGE_PHP artisan optimize',
        '    $FORGE_PHP artisan horizon:terminate',
        'fi',
    ]);

    expect(preflightLevels(Fixtures::snapshot(['deployment_script' => ['content' => $script]])))->not->toHaveKey('script.lines');
});

it('reads DNS for what cutover will involve', function (array $records, string $key, string $level) {
    targetServer();
    dnsAnswers($records);

    expect(preflightLevels(Fixtures::snapshot())[$key] ?? null)->toBe($level);
})->with([
    'points at the old server, short TTL' => [[['ip' => Fixtures::SOURCE_IP, 'ttl' => 60]], 'dns', 'ok'],
    'long TTL' => [[['ip' => Fixtures::SOURCE_IP, 'ttl' => 86400]], 'dns.ttl', 'warn'],
    'behind a proxy' => [[['ip' => '198.51.100.7', 'ttl' => 300]], 'dns.proxy', 'warn'],
    'no record' => [[], 'dns', 'warn'],
]);

it('names Cloudflare when the site is behind it, and says what cutover means there', function (array $ips, string $title, string $detail) {
    targetServer();
    dnsAnswers(array_map(fn (string $ip) => ['ip' => $ip, 'ttl' => 86400], $ips));

    $checks = collect(app(Preflight::class)->api(Fixtures::snapshot(), 2, ['name' => 'shop', 'user' => 'shop']))->keyBy('key');

    expect($checks['dns.proxy']['level'])->toBe('warn')
        ->and($checks['dns.proxy']['title'])->toBe(Fixtures::DOMAIN.$title)
        ->and($checks['dns.proxy']['detail'])->toContain($detail)
        // The TTL of a proxied record plays no part in the switch.
        ->and($checks)->not->toHaveKey('dns.ttl');
})->with([
    'Cloudflare' => [['188.114.97.5', '188.114.96.5'], ' is behind Cloudflare', 'change the A record in Cloudflare to the new server\'s address and leave it proxied'],
    'another proxy' => [['198.51.100.7'], ' does not resolve to the old server', 'something sits in front'],
]);

it('refuses the same server as source and target', function () {
    targetServer();

    $snapshot = Fixtures::snapshot();
    $snapshot['server']['id'] = 2;

    expect(preflightLevels($snapshot)['target.same'] ?? null)->toBe('block');
});

it('says nothing about time zones when Forge does not report one', function () {
    targetServer(['server' => ['id' => 2, 'name' => 'new-server', 'ip_address' => Fixtures::TARGET_IP, 'database_type' => 'mysql8', 'is_ready' => true]]);

    expect(preflightLevels(Fixtures::snapshot()))->not->toHaveKey('target.timezone');
});

it('lists what has to be done by hand', function () {
    $items = implode("\n", Preflight::manualItems(Fixtures::snapshot(['heartbeats' => [['id' => 1, 'name' => 'nightly']]])));

    expect($items)->toContain('Password protection "Staff"', 'Deployment notifications', 'encryption key', 'Nginx', 'deploy hook URL', 'Heartbeats', 'allow-lists');
});

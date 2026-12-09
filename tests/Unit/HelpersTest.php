<?php

use App\Migration\QueueTargets;
use App\Migration\Redactor;
use App\Migration\SnapshotBuilder;
use App\Migration\Steps\CreateTargetSite;
use App\Migration\Steps\RemoveSourceCronEntries;
use App\Ssh\DatabaseCopier;
use App\Ssh\RemoteMysql;
use App\Ssh\RemoteRedis;
use App\Ssh\SitePaths;
use App\Ssh\SshConnection;

// ----- redaction ------------------------------------------------------------------

it('masks values of credential-looking .env keys but not ordinary ones', function () {
    $redactor = (new Redactor)->addFromEnv(implode("\n", [
        'APP_NAME=Shopfront',
        'APP_URL=https://shop.example.com',
        'APP_KEY=base64:abcdefghijklmnop',
        'DB_PASSWORD=hunter2hunter2',
        'STRIPE_SECRET=sk_live_123456',
        'MAIL_HOST=smtp.example.com',
        'SENTRY_LARAVEL_DSN=https://key@sentry.example/1',
        'PUSHER_APP_KEY=pusher-key-1',
        'SHORT_TOKEN=abc',
    ]));

    $text = 'Shopfront at https://shop.example.com via smtp.example.com used hunter2hunter2, sk_live_123456, base64:abcdefghijklmnop, https://key@sentry.example/1, pusher-key-1 and abc';

    expect($redactor->redact($text))->toBe('Shopfront at https://shop.example.com via smtp.example.com used ********, ********, ********, ********, ******** and abc');
});

it('masks secrets added by hand and ignores empty ones', function () {
    $redactor = (new Redactor)->add('generated-password', null, '');

    expect($redactor->redact('password=generated-password'))->toBe('password=********')
        ->and((new Redactor)->redact('nothing to hide'))->toBe('nothing to hide');
});

// ----- paths and PHP versions --------------------------------------------------------

it('reads the full paths Forge reports for a site, and gives back the relative ones a new site is created with', function (array $site, string $root, string $app, string $rootDirectory, string $webDirectory) {
    $paths = SitePaths::for(['name' => 'shop.example.com', ...$site], 'php83');

    expect([$paths->root, $paths->app, $paths->rootDirectory, $paths->webDirectory])->toBe([$root, $app, $rootDirectory, $webDirectory]);
})->with([
    // The first is a real site's answer, with only the name changed.
    'zero-downtime' => [
        ['user' => 'forge', 'zero_downtime_deployments' => true, 'root_directory' => '/home/forge/shop.example.com/current', 'web_directory' => '/home/forge/shop.example.com/current/public'],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com/current', '/', '/public',
    ],
    'deployed in place' => [
        ['user' => 'forge', 'root_directory' => '/home/forge/shop.example.com', 'web_directory' => '/home/forge/shop.example.com/public'],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com', '/', '/public',
    ],
    'isolated' => [
        ['user' => 'shop', 'isolated' => true, 'zero_downtime_deployments' => true, 'root_directory' => '/home/shop/shop.example.com/current', 'web_directory' => '/home/shop/shop.example.com/current/public'],
        '/home/shop/shop.example.com', '/home/shop/shop.example.com/current', '/', '/public',
    ],
    'application in a subdirectory of the repository' => [
        ['zero_downtime_deployments' => true, 'root_directory' => '/home/forge/shop.example.com/current/backend', 'web_directory' => '/home/forge/shop.example.com/current/backend/public'],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com/current/backend', '/backend', '/public',
    ],
    'served from the application directory itself' => [
        ['root_directory' => '/home/forge/shop.example.com', 'web_directory' => '/home/forge/shop.example.com'],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com', '/', '/',
    ],
    'a site directory that is not named after the site' => [
        ['zero_downtime_deployments' => true, 'root_directory' => '/home/forge/shop/current', 'web_directory' => '/home/forge/shop/current/web'],
        '/home/forge/shop', '/home/forge/shop/current', '/', '/web',
    ],
    'trailing slashes' => [
        ['root_directory' => '/home/forge/shop.example.com/', 'web_directory' => '/home/forge/shop.example.com/public/'],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com', '/', '/public',
    ],
    'relative, as a new site is described' => [
        ['zero_downtime_deployments' => true, 'root_directory' => '/backend', 'web_directory' => '/public'],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com/current/backend', '/backend', '/public',
    ],
    'nothing given' => [
        [],
        '/home/forge/shop.example.com', '/home/forge/shop.example.com', '/', '/public',
    ],
]);

it('works out where a site lives on disk', function (array $site, string $user, string $root, string $app, string $php) {
    $paths = SitePaths::for(['name' => 'shop.example.com', ...$site], 'php83');

    expect([$paths->user, $paths->root, $paths->app, $paths->php])->toBe([$user, $root, $app, $php]);
})->with([
    'plain' => [['php_version' => 'php84'], 'forge', '/home/forge/shop.example.com', '/home/forge/shop.example.com', 'php8.4'],
    'isolated' => [['user' => 'shop', 'php_version' => '8.2'], 'shop', '/home/shop/shop.example.com', '/home/shop/shop.example.com', 'php8.2'],
    'zero-downtime' => [['zero_downtime_deployments' => true, 'php_version' => 'php8.4'], 'forge', '/home/forge/shop.example.com', '/home/forge/shop.example.com/current', 'php8.4'],
    'subdirectory' => [['root_directory' => '/backend', 'zero_downtime_deployments' => true], 'forge', '/home/forge/shop.example.com', '/home/forge/shop.example.com/current/backend', 'php8.3'],
    'root directory "/"' => [['root_directory' => '/'], 'forge', '/home/forge/shop.example.com', '/home/forge/shop.example.com', 'php8.3'],
]);

it('reads PHP versions in every form Forge uses', function (mixed $input, ?string $dotted, ?string $enum, string $binary) {
    expect(SitePaths::dotted($input))->toBe($dotted)
        ->and(SitePaths::forgeEnum($input))->toBe($enum)
        ->and(SitePaths::phpBinary($input))->toBe($binary);
})->with([
    ['php84', '8.4', 'php84', 'php8.4'],
    ['8.4', '8.4', 'php84', 'php8.4'],
    ['php8.3', '8.3', 'php83', 'php8.3'],
    [8.2, '8.2', 'php82', 'php8.2'],
    ['PHP 8.5', '8.5', 'php85', 'php8.5'],
    [null, null, null, 'php'],
    ['', null, null, 'php'],
]);

// ----- repository and site helpers -----------------------------------------------------

it('turns a clone URL into the owner/name form Forge wants', function (?string $url, ?string $provider, ?string $expected) {
    expect(CreateTargetSite::repositoryName($url, $provider))->toBe($expected);
})->with([
    ['git@github.com:acme/shop.git', 'github', 'acme/shop'],
    ['https://github.com/acme/shop', 'github', 'acme/shop'],
    ['https://gitlab.com/group/sub/shop.git', 'gitlab', 'group/sub/shop'],
    ['acme/shop', 'github', 'acme/shop'],
    ['git@git.example.com:acme/shop.git', 'custom', 'git@git.example.com:acme/shop.git'],
    ['https://github.com/acme/shop', 'GitHub', 'acme/shop'],
    ['git@git.example.com:acme/shop.git', 'Custom', 'git@git.example.com:acme/shop.git'],
    [null, 'github', null],
]);

it('turns the name Forge gives a repository provider into the keyword it takes', function (?string $name, ?string $keyword) {
    expect(CreateTargetSite::provider($name))->toBe($keyword);
})->with([
    ['GitHub', 'github'],
    ['github', 'github'],
    ['GitLab', 'gitlab'],
    ['Bitbucket', 'bitbucket'],
    ['gitlab-custom', 'gitlab-custom'],
    ['GitLab (Self-hosted)', 'gitlab-custom'],
    ['Custom', 'custom'],
    ['Codeberg', null],
    ['', null],
    [null, null],
]);

it('accepts shared paths as a map, a list of pairs or a list of names', function () {
    expect(CreateTargetSite::sharedPaths(['storage' => 'storage', 'public/uploads' => 'uploads']))
        ->toBe([['from' => 'storage', 'to' => 'storage'], ['from' => 'public/uploads', 'to' => 'uploads']])
        ->and(CreateTargetSite::sharedPaths([['from' => 'storage', 'to' => 'storage']]))->toBe([['from' => 'storage', 'to' => 'storage']])
        ->and(CreateTargetSite::sharedPaths(['storage']))->toBe([['from' => 'storage', 'to' => 'storage']])
        ->and(CreateTargetSite::sharedPaths(null))->toBe([]);
});

it('recreates a cron entry with the same schedule', function () {
    expect(RemoveSourceCronEntries::definition(['command' => 'php artisan reports:send', 'user' => 'forge', 'frequency' => 'Nightly', 'cron' => '0 0 * * *']))
        ->toBe(['command' => 'php artisan reports:send', 'user' => 'forge', 'frequency' => 'nightly'])
        ->and(RemoveSourceCronEntries::definition(['command' => 'php artisan x', 'frequency' => 'Custom', 'cron' => '*/7 * * * *']))
        ->toBe(['command' => 'php artisan x', 'user' => 'forge', 'frequency' => 'custom', 'cron' => '*/7 * * * *'])
        ->and(RemoveSourceCronEntries::definition(['command' => 'php artisan x', 'user' => 'shop', 'frequency' => 'every five minutes', 'cron' => '*/5 * * * *']))
        ->toBe(['command' => 'php artisan x', 'user' => 'shop', 'frequency' => 'custom', 'cron' => '*/5 * * * *']);
});

it('recognises the scheduler\'s own cron entry', function () {
    expect(SnapshotBuilder::isSchedulerCommand('php8.4 /home/forge/shop.example.com/artisan schedule:run'))->toBeTrue()
        ->and(SnapshotBuilder::isSchedulerCommand('php artisan schedule:run >> /dev/null 2>&1'))->toBeTrue()
        ->and(SnapshotBuilder::isSchedulerCommand('php artisan reports:send'))->toBeFalse();
});

// ----- database comparison ---------------------------------------------------------------

it('reports tables that differ between two fingerprints', function () {
    $source = ['users' => ['rows' => 10, 'checksum' => 'aaa'], 'orders' => ['rows' => 5, 'checksum' => 'bbb'], 'logs' => ['rows' => 1, 'checksum' => 'ccc'], 'old' => ['rows' => 1, 'checksum' => 'x']];
    $target = ['users' => ['rows' => 10, 'checksum' => 'aaa'], 'orders' => ['rows' => 6, 'checksum' => 'bbb'], 'logs' => ['rows' => 1, 'checksum' => 'zzz'], 'new' => ['rows' => 1, 'checksum' => 'x']];

    expect(DatabaseCopier::differences($source, $target))->toBe([
        'old: missing on the second side',
        'new: only on the second side',
        'orders: 5 rows vs 6',
        'logs: same row count, different checksum',
    ])
        ->and(DatabaseCopier::differences($source, $source))->toBe([])
        ->and(DatabaseCopier::differences(['logs' => $source['logs']], ['logs' => $target['logs']], compareChecksums: false))->toBe([]);
});

it('quotes identifiers and strings for MySQL', function () {
    expect(RemoteMysql::quoteIdentifier('my`table'))->toBe('`my``table`')
        ->and(RemoteMysql::quoteString("it's"))->toBe("'it\\'s'");
});

it('removes DEFINER clauses from a dump without touching the data', function () {
    $dump = implode("\n", [
        '/*!50003 CREATE*/ /*!50017 DEFINER=`forge`@`localhost`*/ /*!50003 TRIGGER `orders_ai` AFTER INSERT ON `orders` FOR EACH ROW SET @a = 1 */;',
        '/*!50013 DEFINER=`forge`@`%` SQL SECURITY DEFINER */',
        'CREATE DEFINER=`root`@`127.0.0.1` PROCEDURE `tidy`() BEGIN END;',
        "INSERT INTO `notes` VALUES (1,'see DEFINER=`forge`@`localhost` in the docs');",
        'CREATE TABLE `notes` (`id` int);',
    ]);

    // The real sed expression from the dump pipeline, run locally.
    $ssh = new SshConnection('203.0.113.10', 22, 'forge', '/dev/null', '/dev/null');
    $mysql = new RemoteMysql($ssh, ['database' => 'shop', 'username' => 'forge', 'password' => 'x', 'host' => '127.0.0.1', 'port' => 3306]);

    $configFile = new ReflectionProperty($mysql, 'configFile');
    $configFile->setValue($mysql, '.fm-test.cnf');

    $command = $mysql->dumpCommand(gtidFlag: true);
    preg_match("/sed -E '[^']+'/", $command, $sed);

    $process = proc_open($sed[0], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $dump);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    proc_close($process);

    $lines = explode("\n", trim($output));

    expect($lines[0])->toBe('/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `orders_ai` AFTER INSERT ON `orders` FOR EACH ROW SET @a = 1 */;')
        ->and($lines[1])->toBe('/*!50013  SQL SECURITY DEFINER */')
        ->and($lines[2])->toBe('CREATE  PROCEDURE `tidy`() BEGIN END;')
        ->and($lines[3])->toBe("INSERT INTO `notes` VALUES (1,'see DEFINER=`forge`@`localhost` in the docs');")
        ->and($lines[4])->toBe('CREATE TABLE `notes` (`id` int);');
});

it('builds a dump that is consistent, complete and compressed, with no password on the command line', function () {
    $ssh = new SshConnection('203.0.113.10', 22, 'forge', '/dev/null', '/dev/null');
    $mysql = new RemoteMysql($ssh, ['database' => 'shop', 'username' => 'forge', 'password' => 'super-secret-pw', 'host' => 'localhost', 'port' => 3306]);
    (new ReflectionProperty($mysql, 'configFile'))->setValue($mysql, '.fm-test.cnf');

    $dump = $mysql->dumpCommand(gtidFlag: true);
    $structure = $mysql->dumpCommand(noData: true, gtidFlag: false);
    $import = $mysql->importCommand();

    expect($dump)->toContain('mysqldump', '--defaults-extra-file=', '.fm-test.cnf', '--single-transaction', '--routines', '--triggers', '--hex-blob', '--no-tablespaces', '--default-character-set=utf8mb4', '--set-gtid-purged=OFF', "'shop'", '| gzip -c')
        ->not->toContain('super-secret-pw', '--no-data')
        ->and($structure)->toContain('--no-data')->not->toContain('--set-gtid-purged')
        ->and($import)->toContain('gunzip -c | mysql', '--default-character-set=utf8mb4', "'shop'")->not->toContain('super-secret-pw');
});

it('refuses to build commands before its credentials file exists', function () {
    $ssh = new SshConnection('203.0.113.10', 22, 'forge', '/dev/null', '/dev/null');
    $mysql = new RemoteMysql($ssh, ['database' => 'shop', 'username' => 'forge', 'password' => 'x']);

    expect(fn () => $mysql->importCommand())->toThrow(RuntimeException::class);
});

// ----- Redis and queues -------------------------------------------------------------------

it('escapes glob characters in a Redis prefix', function () {
    expect(RemoteRedis::escapeGlob('shop_database_'))->toBe('shop_database_')
        ->and(RemoteRedis::escapeGlob('shop[1]*?'))->toBe('shop\\[1\\]\\*\\?');
});

it('finds the queues to drain from Horizon supervisors', function () {
    $app = [
        'queue' => ['default' => 'redis', 'driver' => 'redis', 'queue' => 'default'],
        'redis' => ['connections' => ['default' => [], 'cache' => []]],
        'horizon' => ['supervisors' => [
            'supervisor-1' => ['connection' => 'redis', 'queue' => ['default', 'mail'], 'timeout' => 60, 'tries' => 1, 'memory' => 128],
            'supervisor-2' => ['connection' => 'redis', 'queue' => ['mail', 'exports'], 'timeout' => 900, 'tries' => 3, 'memory' => 512],
        ]],
    ];

    expect(QueueTargets::from($app))->toBe([
        ['connection' => 'redis', 'queue' => ['default', 'mail', 'exports'], 'timeout' => 900, 'tries' => 3, 'memory' => 512, 'driver' => 'redis'],
    ]);
});

it('finds the queues to drain from worker processes, and falls back to the default queue', function () {
    $app = ['queue' => ['default' => 'database', 'driver' => 'database', 'queue' => 'default'], 'redis' => ['connections' => []], 'horizon' => ['supervisors' => []]];

    expect(QueueTargets::from($app, [
        ['command' => 'php8.4 artisan queue:work --queue=mail,default --timeout=120 --tries=2'],
        ['command' => 'php8.4 artisan horizon'],
    ]))->toBe([
        ['connection' => 'database', 'queue' => ['mail', 'default'], 'timeout' => 120, 'tries' => 2, 'memory' => 128, 'driver' => 'database'],
    ])
        ->and(QueueTargets::from($app))->toBe([
            ['connection' => 'database', 'queue' => ['default'], 'timeout' => 60, 'tries' => 1, 'memory' => 128, 'driver' => 'database'],
        ])
        ->and(QueueTargets::from(['queue' => ['default' => 'sync', 'driver' => 'sync']]))->toBe([]);
});

it('tells a Redis on the server itself from one both sites would share', function (array $hosts, array $expected) {
    $app = ['redis' => ['connections' => collect($hosts)->map(fn ($host) => ['host' => $host, 'port' => 6379, 'database' => 0])->all()]];

    expect(RemoteRedis::remoteHosts($app))->toBe($expected);
})->with([
    'local' => [['127.0.0.1', 'localhost', null, '', '::1'], []],
    'elsewhere' => [['10.0.0.30', '127.0.0.1', '10.0.0.30', 'redis.internal'], ['10.0.0.30', 'redis.internal']],
    'no Redis at all' => [[], []],
]);

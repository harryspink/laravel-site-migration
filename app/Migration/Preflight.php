<?php

namespace App\Migration;

use App\Forge\ForgeClient;
use App\Ssh\RemoteApp;
use App\Ssh\RemoteMysql;
use App\Ssh\RemoteRedis;
use App\Ssh\SitePaths;
use App\Ssh\Ssh;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everything that can be known before a migration starts.
 *
 * api() only reads from Forge. servers() logs in to both servers, which
 * first installs the tool's SSH key on them — the wizard asks before
 * running it.
 *
 * Each check is ['key', 'level', 'title', 'detail'] with level one of
 * block (the migration cannot start), warn, info or ok.
 */
class Preflight
{
    private const STANDARD_SCRIPT_LINE = '~^\s*(#|$|cd\s|git\s|echo\s|set\s|fi\b|else\b|then\b|done\b|do\b|if\s|\(|\)|\$[A-Z_]+(\(\))?\s*$|[A-Z_]+=|flock\s|touch\s|\(\s*flock|'
        .'(\$FORGE_COMPOSER|composer)\s+(install|dump-autoload)|(npm|pnpm|yarn|bun)\s+(ci|install|run\s+build|build)\b|'
        .'(!\s*)?(\$FORGE_PHP|php[\d.]*)\s+artisan\s+(migrate|optimize|config:cache|route:cache|view:cache|event:cache|storage:link|horizon:terminate|horizon:status|queue:restart|octane:reload|octane:status|reverb:restart|pulse:restart|inertia:stop-ssr|down|up)\b)~';

    /**
     * The applications Forge can name for a site that are not Laravel.
     *
     * Forge's `app_type` cannot confirm a Laravel site: it reports "Custom"
     * for most sites installed from a repository, Laravel ones included, even
     * where Forge's own pages show the framework as Laravel. So only these
     * rule a site out. Whether there really is a Laravel application on the
     * server is settled over SSH, in servers().
     */
    private const OTHER_APPLICATIONS = ['Statamic', 'WordPress', 'phpMyAdmin', 'Symfony', 'Next.js', 'Nuxt.js', 'Static HTML', 'Craft', 'Minecraft'];

    public function __construct(
        private readonly ForgeClient $forge,
        private readonly Ssh $ssh,
        private readonly SiteProbe $probe,
        private readonly SshKeyInstaller $installer,
    ) {}

    /**
     * What Forge says the site is, when that is something other than Laravel.
     *
     * @param  array<string, mixed>  $site
     */
    public static function otherApplication(array $site): ?string
    {
        $type = $site['app_type'] ?? null;

        return in_array($type, self::OTHER_APPLICATIONS, true) ? $type : null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array{name: string, user: string}  $database
     * @return array<int, array{key: string, level: string, title: string, detail: string}>
     */
    public function api(array $snapshot, int $targetServerId, array $database): array
    {
        $checks = [];
        $add = function (string $key, string $level, string $title, string $detail = '') use (&$checks) {
            $checks[] = compact('key', 'level', 'title', 'detail');
        };

        $site = $snapshot['site'];
        $source = $snapshot['server'];
        $env = EnvEditor::make((string) $snapshot['env']);
        $domain = (string) $site['name'];

        // ---- the old site --------------------------------------------
        if ($other = self::otherApplication($site)) {
            $add('site.type', 'block', 'Not a Laravel site', 'This tool migrates Laravel sites only; Forge reports this one as "'.$other.'".');
        }

        if (blank($site['repository']['url'] ?? null)) {
            $add('site.repository', 'block', 'No git repository', 'The site has no repository attached in Forge, so it cannot be recreated by cloning.');
        } elseif (Steps\CreateTargetSite::provider($site['repository']['provider'] ?? null) === null) {
            $add('site.provider', 'block', 'The repository\'s provider is not recognised', 'Forge names it "'.($site['repository']['provider'] ?? '').'". This tool knows GitHub, GitLab, Bitbucket, self-hosted GitLab and custom repositories.');
        }

        if ($site['uses_envoyer'] ?? false) {
            $add('site.envoyer', 'block', 'Deployed by Envoyer', 'Sites deployed by Envoyer are not supported.');
        }

        if (in_array($site['status'] ?? null, ['creating', 'installing', 'removing', 'uninstalling', 'failed'], true)) {
            $add('site.status', 'block', 'The site is not in a stable state', "Forge reports status \"{$site['status']}\".");
        }

        if ($snapshot['integrations']['maintenance']['enabled'] ?? false) {
            $add('site.maintenance', 'warn', 'The site is in maintenance mode right now', 'Take it out of maintenance mode before the final cutover, so the tool controls the downtime window from a known state.');
        }

        // ---- the new server ------------------------------------------
        $target = $this->forge->server($targetServerId);

        if ((int) $target['id'] === (int) $source['id']) {
            $add('target.same', 'block', 'Source and target are the same server');
        }

        if (! ($target['is_ready'] ?? true) || ($target['revoked'] ?? false)) {
            $add('target.ready', 'block', 'The new server is not ready', 'Forge reports it as not ready, or its access has been revoked.');
        }

        $php = SitePaths::dotted($site['php_version'] ?? $source['php_version'] ?? null);
        $installed = collect($this->forge->phpVersions($targetServerId))->map(fn ($version) => SitePaths::dotted($version['version'] ?? null))->filter();

        $php && $installed->contains($php)
            ? $add('target.php', 'ok', "PHP {$php} is installed on the new server")
            : $add('target.php', 'block', 'PHP '.($php ?? '?').' is not installed on the new server', 'Install it in Forge first. Installed: '.($installed->implode(', ') ?: 'none reported').'.');

        $sourceEngine = (string) ($source['database_type'] ?? '');
        $targetEngine = (string) ($target['database_type'] ?? '');

        if (! str_starts_with($sourceEngine, 'mysql') || ! str_starts_with($targetEngine, 'mysql')) {
            $add('target.engine', 'block', 'Both servers must run MySQL', 'Old server: '.($sourceEngine ?: 'none').'. New server: '.($targetEngine ?: 'none').'.');
        } else {
            $add('target.engine', 'ok', "MySQL on both servers ({$sourceEngine} → {$targetEngine})");
        }

        $sourceZone = $source['timezone'] ?? null;
        $targetZone = $target['timezone'] ?? null;

        // Only when Forge reports both: a missing value says nothing.
        if ($sourceZone && $targetZone && $sourceZone !== $targetZone) {
            $add('target.timezone', 'warn', 'The servers are in different time zones', "Old: {$sourceZone}. New: {$targetZone}. Scheduled tasks and MySQL's NOW() follow the server.");
        }

        foreach (['php/max-upload-size' => 'PHP max upload size', 'php/max-execution-time' => 'PHP max execution time'] as $path => $label) {
            $old = $this->setting((int) $source['id'], $path);
            $new = $this->setting($targetServerId, $path);

            if ($old !== null && $new !== null && $old !== $new) {
                $add('target.'.$path, 'warn', "{$label} differs", "Old server: {$old}. New server: {$new}.");
            }
        }

        // ---- name clashes on the new server --------------------------
        $names = collect($snapshot['domains'])->pluck('name')->push($domain)->unique();
        $clash = collect($this->forge->sites($targetServerId))->first(
            fn (array $other) => $names->contains($other['name']) || collect($other['aliases'] ?? [])->intersect($names)->isNotEmpty()
        );

        $clash
            ? $add('target.domain', 'block', "A site for {$clash['name']} already exists on the new server")
            : $add('target.domain', 'ok', "No site for {$domain} on the new server");

        if (collect($this->forge->databases($targetServerId, ['name' => $database['name']]))->contains('name', $database['name'])) {
            $add('target.database', 'block', "A database named {$database['name']} already exists on the new server", 'Choose another database name.');
        }

        if (collect($this->forge->databaseUsers($targetServerId))->contains('name', $database['user'])) {
            $add('target.database_user', 'block', "A database user named {$database['user']} already exists on the new server", 'Choose another user name.');
        }

        // ---- .env ------------------------------------------------------
        $connection = $env->get('DB_CONNECTION');

        if ($connection !== null && ! in_array($connection, ['mysql', 'mariadb'], true)) {
            $add('env.connection', 'block', "The site's database connection is \"{$connection}\"", 'Only MySQL is supported.');
        }

        if (blank($env->get('DB_DATABASE')) || blank($env->get('DB_USERNAME'))) {
            $add('env.credentials', 'block', 'DB_DATABASE or DB_USERNAME is missing from the .env');
        }

        foreach (['DB_URL', 'DATABASE_URL'] as $key) {
            if (filled($env->get($key))) {
                $add('env.url', 'block', "{$key} is set", 'A database URL overrides DB_HOST, DB_DATABASE and the rest, which are the keys this tool rewrites. Remove it from the old site first.');
            }
        }

        $local = array_filter(['127.0.0.1', 'localhost', $source['ip_address'] ?? null, $source['private_ip_address'] ?? null]);

        if (filled($env->get('DB_HOST')) && ! in_array($env->get('DB_HOST'), $local, true)) {
            $add('env.host', 'block', 'The database is not on the old server', "DB_HOST is {$env->get('DB_HOST')}. This tool moves databases that live on the same server as the site.");
        }

        $ips = array_filter([$source['ip_address'] ?? null, $source['private_ip_address'] ?? null]);
        $mentions = collect($env->all())->filter(fn ($value, $key) => $key !== 'DB_HOST' && Str::contains((string) $value, $ips))->keys();

        if ($mentions->isNotEmpty()) {
            $add('env.source_ip', 'warn', 'The .env mentions the old server\'s IP address', 'Keys: '.$mentions->implode(', ').'. They are copied unchanged; update them on the new site if they should point at the new server.');
        }

        $hosts = collect($env->all())->filter(fn ($value, $key) => str_ends_with($key, '_HOST') && $names->contains((string) $value))->keys();

        if ($hosts->isNotEmpty()) {
            $add('env.hostname', 'warn', 'The site calls itself by its public name', 'Keys: '.$hosts->implode(', ').'. Until DNS moves, calls the new site makes to that name reach the old server.');
        }

        $extra = collect($env->all())->keys()->filter(fn ($key) => preg_match('/^(DB_.+_(DATABASE|HOST)|.+_DB_(DATABASE|HOST))$/', $key));

        if ($extra->isNotEmpty()) {
            $add('env.extra', 'warn', 'The site may use more than one database', 'Keys: '.$extra->implode(', ').'. Only the main connection (DB_DATABASE) is copied.');
        }

        if (($snapshot['integrations']['octane']['enabled'] ?? false) && blank($env->get('OCTANE_SERVER'))) {
            $add('env.octane', 'warn', 'Octane is enabled but OCTANE_SERVER is not in the .env', 'The server type will be read from the application\'s config during rehearsal.');
        }

        // ---- things that need a person --------------------------------
        if (filled($snapshot['deploy_key'] ?? null)) {
            $add('site.deploy_key', 'warn', 'The site clones with a deploy key', 'The rehearsal will pause and show a new deploy key for you to add to the repository.');
        }

        // Forge's API description lists only root and forge as the user of a background process.
        $ownUser = collect($snapshot['background_processes'] ?? [])
            ->reject(fn (array $process) => in_array($process['user'] ?? 'forge', ['root', 'forge'], true));

        if ($ownUser->isNotEmpty()) {
            $add(
                'site.process_user',
                'warn',
                'Background processes run as "'.$ownUser->pluck('user')->unique()->implode('", "').'"',
                "Forge's API may only accept root or forge as the user of a background process. If it refuses these at go-live, the tool starts everything else, then pauses and asks you to create them by hand in Forge:\n".$ownUser->pluck('command')->implode("\n"),
            );
        }

        $related = collect($snapshot['related']['jobs'] ?? [])->pluck('command')
            ->merge(collect($snapshot['related']['processes'] ?? [])->pluck('command'));

        if ($related->isNotEmpty()) {
            $add('site.related', 'warn', 'Server-level cron entries or processes mention this site', "They are not attached to the site in Forge, so they are not copied:\n".$related->implode("\n"));
        }

        $this->scriptChecks((string) ($snapshot['deployment_script']['content'] ?? ''), $add);
        $this->dnsChecks($domain, (string) ($source['ip_address'] ?? ''), $add);

        return $checks;
    }

    /**
     * Checks that need a login on both servers.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{checks: array<int, array{key: string, level: string, title: string, detail: string}>, untracked_files: array<int, string>, app: array<string, mixed>}
     */
    public function servers(array $snapshot, int $targetServerId): array
    {
        $checks = [];
        $add = function (string $key, string $level, string $title, string $detail = '') use (&$checks) {
            $checks[] = compact('key', 'level', 'title', 'detail');
        };

        $source = $snapshot['server'];
        $target = $this->forge->server($targetServerId);
        $paths = SitePaths::for($snapshot['site'], $source['php_version'] ?? null);
        $result = ['checks' => &$checks, 'untracked_files' => [], 'app' => []];

        try {
            $sourceSsh = $this->installer->ensure($source);
            $targetSsh = $this->installer->ensure($target);
            $siteSsh = $paths->user === 'forge' ? $sourceSsh : $this->installer->ensure($source, $paths->user);
            $add('ssh', 'ok', 'SSH works to both servers');
        } catch (Throwable $e) {
            $add('ssh', 'block', 'SSH does not work to both servers', $e->getMessage());

            return $result;
        }

        // ---- the application ------------------------------------------
        $app = new RemoteApp($siteSsh, $paths);
        $inspected = [];

        try {
            if (! $app->exists()) {
                $add('app', 'block', 'No application found on the old server', "Expected a Laravel application at {$paths->app}.");
            } else {
                $inspected = $app->inspect();
                $result['app'] = $inspected;
                $result['untracked_files'] = $app->untrackedFiles(
                    array_column(Steps\CreateTargetSite::sharedPaths($snapshot['site']['shared_paths'] ?? null), 'from'),
                );
                $add('app', 'ok', 'Application found: Laravel '.($inspected['laravel'] ?? '?'), sprintf(
                    'Queue: %s. Cache: %s. Sessions: %s.',
                    $inspected['queue']['driver'] ?? '?',
                    $inspected['cache']['driver'] ?? '?',
                    $inspected['session']['driver'] ?? '?',
                ));
            }
        } catch (Throwable $e) {
            $add('app', 'block', 'The application on the old server could not be read', $e->getMessage());
        }

        // ---- the database ---------------------------------------------
        $sourceVersion = null;
        $bytes = 0;

        try {
            (new RemoteMysql($sourceSsh, TargetPlan::sourceDatabase((string) $snapshot['env'])))->using(function (RemoteMysql $mysql) use (&$sourceVersion, &$bytes, $add) {
                $sourceVersion = $mysql->identity()['version'];
                $bytes = (int) ($mysql->query('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE();')[0][0] ?? 0);
                $mysql->dryRunDump();

                $add('database', 'ok', 'The database can be dumped', sprintf('MySQL %s, %d tables, about %s.', $sourceVersion, count($mysql->tables()), self::size($bytes)));
            });
        } catch (Throwable $e) {
            $add('database', 'block', 'The database on the old server cannot be dumped', $e->getMessage());
        }

        $targetVersion = $targetSsh->tryRun("mysqld --version 2>/dev/null | grep -oE '[0-9]+\\.[0-9]+\\.[0-9]+' | sed -n '1p'");

        if ($sourceVersion && $targetVersion->trimmed() !== '' && version_compare($targetVersion->trimmed(), self::numeric($sourceVersion), '<')) {
            $add('database.version', 'warn', 'The new server runs an older MySQL', "Old: {$sourceVersion}. New: {$targetVersion->trimmed()}. Importing into an older version can fail.");
        }

        $free = (int) $targetSsh->tryRun("df -Pk /home | awk 'NR==2 {print \$4}'")->trimmed() * 1024;

        if ($free > 0 && $free < $bytes * 3 + 1024 ** 3) {
            $add('disk', 'warn', 'The new server is short of disk space', 'Free on /home: '.self::size($free).'. The database is about '.self::size($bytes).'.');
        }

        // ---- PHP and Node ---------------------------------------------
        $modules = fn ($ssh) => collect($ssh->tryRun($paths->php.' -m 2>/dev/null')->lines())
            ->map(fn ($line) => strtolower(trim($line)))->reject(fn ($line) => $line === '' || str_starts_with($line, '['))->unique();

        $missing = $modules($sourceSsh)->diff($modules($targetSsh));

        if ($missing->isNotEmpty()) {
            $add('php.modules', 'warn', 'PHP extensions missing on the new server', $missing->implode(', '));
        }

        $nodeOld = $sourceSsh->tryRun('node -v 2>/dev/null')->trimmed();
        $nodeNew = $targetSsh->tryRun('node -v 2>/dev/null')->trimmed();

        if ($nodeOld !== '' && Str::before($nodeOld, '.') !== Str::before($nodeNew, '.')) {
            $add('node', 'warn', 'Node.js differs between the servers', "Old: {$nodeOld}. New: ".($nodeNew ?: 'not installed').'. The front-end build runs on the new server.');
        }

        // ---- services the .env expects on localhost -------------------
        $env = EnvEditor::make((string) $snapshot['env']);
        $closed = [];

        foreach ($env->all() as $key => $value) {
            if (! str_ends_with($key, '_HOST') || ! in_array($value, ['127.0.0.1', 'localhost'], true) || in_array($key, ['DB_HOST', 'MAIL_HOST'], true)) {
                continue;
            }

            $port = (int) $env->get(Str::beforeLast($key, '_HOST').'_PORT');

            if ($port > 0 && $targetSsh->tryRun("timeout 3 bash -c 'exec 3<>/dev/tcp/127.0.0.1/{$port}'")->failed()) {
                $closed[] = Str::beforeLast($key, '_HOST')." (port {$port})";
            }
        }

        if ($closed !== []) {
            $add('services', 'warn', 'Services the site expects on localhost are not running on the new server', implode(', ', $closed));
        }

        // ---- Redis key prefix -----------------------------------------
        $this->redisCheck($inspected, $targetSsh, $add);

        // ---- repository access ----------------------------------------
        $this->repositoryCheck($snapshot, $targetSsh, $add);

        return $result;
    }

    /**
     * Things the tool cannot copy, for the review screen and the checklist after cutover.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<int, string>
     */
    public static function manualItems(array $snapshot): array
    {
        $items = [];

        foreach ($snapshot['security_rules'] ?? [] as $rule) {
            $items[] = 'Password protection "'.$rule['name'].'" on '.($rule['path'] ?: '/').': Forge does not keep the passwords, so recreate the rule on the new site.';
        }

        $items[] = 'Deployment notifications (Slack, Discord, Telegram, email) are not available through Forge\'s API: set them up on the new site.';
        $items[] = 'If the site uses an encrypted .env file, enter its encryption key on the new site.';
        $items[] = 'If the old site\'s Nginx configuration was edited by hand, apply the same edits to the new site. The tool never overwrites Nginx configuration.';

        if (filled($snapshot['site']['deployment_url'] ?? null)) {
            $items[] = 'The new site has a new deploy hook URL: update CI or anything else that triggers deployments.';
        }

        if (($snapshot['heartbeats'] ?? []) !== []) {
            $items[] = 'Heartbeats get new ping URLs on the new site: update whatever pings them.';
        }

        $items[] = 'The site\'s outbound IP address changes: update any third-party allow-lists (payment providers, APIs, remote databases).';

        return $items;
    }

    private function scriptChecks(string $script, callable $add): void
    {
        $unusual = collect(preg_split('/\R/', $script))
            ->map(fn ($line) => trim($line))
            ->reject(fn ($line) => preg_match(self::STANDARD_SCRIPT_LINE, $line))
            ->values();

        if ($unusual->isNotEmpty()) {
            $add('script.lines', 'warn', 'The deployment script does more than install, build and migrate', "These lines run for real when the rehearsal deploys the new site:\n".$unusual->take(12)->implode("\n"));
        }

        if (preg_match_all('/daemon-\d+/', $script, $m)) {
            $add('script.daemons', 'warn', 'The deployment script names Supervisor processes by id', implode(', ', array_unique($m[0])).' will have different ids on the new server, where these lines would fail or restart another site\'s process.');
        }
    }

    private function dnsChecks(string $domain, string $sourceIp, callable $add): void
    {
        $records = $this->probe->dns($domain);

        if ($records === []) {
            $add('dns', 'warn', "No A record found for {$domain}");

            return;
        }

        $ttl = collect($records)->max('ttl');
        $limit = (int) config('migrator.max_dns_ttl');

        $ips = collect($records)->pluck('ip')->all();
        $front = SiteProbe::front($ips, $sourceIp, null);

        if ($front === 'cloudflare') {
            $add('dns.proxy', 'warn', "{$domain} is behind Cloudflare", 'It resolves to Cloudflare\'s addresses ('.implode(', ', $ips).'), not to the old server. At cutover you change the A record in Cloudflare to the new server\'s address and leave it proxied. That takes effect within seconds, with no DNS TTL to wait for.');
        } elseif ($front === 'proxy') {
            $add('dns.proxy', 'warn', "{$domain} does not resolve to the old server", 'It resolves to '.implode(', ', $ips).', so something sits in front (a CDN, proxy or load balancer). Cutover then means changing that service\'s origin, not public DNS.');
        } elseif ($ttl > $limit) {
            $add('dns.ttl', 'warn', "The DNS TTL is {$ttl}s", "After you switch DNS, visitors keep reaching the old server for up to that long. Lower it to {$limit}s or less well before the final cutover.");
        } else {
            $add('dns', 'ok', "DNS points at the old server (TTL {$ttl}s)");
        }
    }

    /** @param  array<string, mixed>  $app */
    private function redisCheck(array $app, $targetSsh, callable $add): void
    {
        $usesRedis = in_array('redis', [$app['cache']['driver'] ?? null, $app['queue']['driver'] ?? null, $app['session']['driver'] ?? null], true);

        if (! $usesRedis) {
            return;
        }

        if ($elsewhere = RemoteRedis::remoteHosts($app)) {
            $add(
                'redis.shared',
                'warn',
                'The site\'s Redis is not on its own server ('.implode(', ', $elsewhere).')',
                'The new site will use that same Redis. From the rehearsal on, the two sites share cache, sessions and queues: a job queued while trying out the new site is run by the live site\'s workers, and deploying the new site restarts the live site\'s Horizon. The tool leaves that Redis alone.',
            );

            return;
        }

        $prefix = (string) ($app['redis']['prefix'] ?? '');

        if ($prefix === '') {
            $add('redis', 'warn', 'The application has no Redis key prefix', 'Its keys cannot be told apart from other sites\' on a shared Redis.');

            return;
        }

        $pattern = escapeshellarg(RemoteRedis::escapeGlob($prefix).'*');
        $script = collect($app['redis']['connections'] ?? [])->pluck('database')->unique()
            ->map(fn ($database) => 'redis-cli -n '.(int) $database." --scan --pattern {$pattern} 2>&1 | sed -n '1,3p'")
            ->implode("\n");

        $found = $targetSsh->tryRun($script."\ntrue", 60);

        if (preg_match('/NOAUTH|WRONGPASS|Could not connect|command not found/i', $found->output.$found->errorOutput)) {
            $add('redis', 'warn', 'Redis on the new server could not be inspected', trim($found->output.$found->errorOutput));
        } elseif ($found->trimmed() !== '') {
            $add('redis', 'block', 'Another site on the new server uses the same Redis key prefix', "Keys starting with \"{$prefix}\" already exist there. The two sites would share cache and queues. Give one of them a different REDIS_PREFIX or APP_NAME.");
        } else {
            $add('redis', 'ok', 'No clash in Redis on the new server', "Prefix \"{$prefix}\".");
        }
    }

    /** @param  array<string, mixed>  $snapshot */
    private function repositoryCheck(array $snapshot, $targetSsh, callable $add): void
    {
        $repository = $snapshot['site']['repository'] ?? [];
        $hosts = ['github' => 'github.com', 'gitlab' => 'gitlab.com', 'bitbucket' => 'bitbucket.org'];
        $host = $hosts[Steps\CreateTargetSite::provider($repository['provider'] ?? null) ?? ''] ?? null;

        // Sites that clone with their own key, or as an isolated user, do not use the server's key.
        if (! $host || filled($snapshot['deploy_key'] ?? null) || ($snapshot['site']['isolated'] ?? false) || blank($repository['url'] ?? null)) {
            return;
        }

        $name = Steps\CreateTargetSite::repositoryName($repository['url'], $repository['provider']);
        $url = escapeshellarg("git@{$host}:{$name}.git");

        $result = $targetSsh->tryRun(
            "GIT_SSH_COMMAND='ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new' timeout 30 git ls-remote --heads {$url} 2>&1 | sed -n '1p'",
            60,
        );

        preg_match('/^[0-9a-f]{40}\s/', $result->trimmed())
            ? $add('repository', 'ok', 'The new server can read the repository')
            : $add('repository', 'warn', 'The new server could not read the repository over SSH', 'Forge may still be able to clone it another way. If the rehearsal fails at "Create the site", add the new server\'s SSH key to your source control account. Answer: '.Str::limit($result->trimmed(), 200));
    }

    private function setting(int $serverId, string $path): ?string
    {
        try {
            $data = $this->forge->one('/orgs/'.$this->forge->organization().'/servers/'.$serverId.'/'.$path);
        } catch (Throwable) {
            return null;
        }

        $values = collect($data)->except(['id', '_type', '_rel'])->filter(fn ($value) => is_scalar($value));

        return $values->isEmpty() ? null : $values->map(fn ($value, $key) => $value)->implode(', ');
    }

    private static function numeric(string $version): string
    {
        return preg_match('/^\d+\.\d+\.\d+/', $version, $m) ? $m[0] : $version;
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => round($bytes / 1024 ** 3, 1).' GB',
            $bytes >= 1024 ** 2 => round($bytes / 1024 ** 2).' MB',
            default => max(1, round($bytes / 1024)).' KB',
        };
    }
}

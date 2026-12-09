<?php

namespace Tests\Support;

use LogicException;
use ParseError;

/**
 * One machine: its unix users, sites, MySQL, Redis and Supervisor
 * configuration, plus an interpreter for exactly the scripts the tool
 * sends over SSH. A script it does not recognise is a failure of the test,
 * not something to answer vaguely: either the tool started sending
 * something new, or what it sends changed shape.
 *
 * Tests change the public state directly (row counts, queue sizes, the
 * deployed commit, what is running…) and read $scripts afterwards.
 */
class FakeServer
{
    /** @var array<string, array<int, string>> unix user => public keys accepted for it */
    public array $authorizedKeys = [];

    /** @var array<string, FakeSite> by site name */
    public array $sites = [];

    public string $mysqlVersion = '8.0.36';

    public string $mysqlUuid;

    /** MySQL's own mysqldump knows --set-gtid-purged; MariaDB's does not. */
    public bool $mysqldumpHasGtidFlag = true;

    /** @var array<string, array{password: string, databases: array<int, string>}> "*" in databases means all */
    public array $mysqlUsers = [];

    /**
     * @var array<string, array{tables: array<string, array{rows: int, checksum: string}>, views: array<int, string>, routines: array<int, array{0: string, 1: string}>}>
     */
    public array $databases = [];

    /** @var array<int, array<int, string>> Redis database number => keys */
    public array $redis = [];

    /** @var array<string, FakeRedis> other Redis servers this machine can reach, by host name or address */
    public array $reachableRedis = [];

    /** @var array<int, string> Supervisor configuration by Forge process id */
    public array $supervisor = [];

    /** @var array<string, array<string, mixed>> unix user => files under */
    public array $home = [];

    /** @var array<int, array{seq: int, user: string, kind: string, script: string, exit: int, output: string}> */
    public array $scripts = [];

    public function __construct(
        public readonly string $name,
        public readonly string $ip,
        public readonly int $sshPort = 22,
    ) {
        $this->mysqlUuid = sprintf('%08x-0000-4000-8000-%012x', crc32($name), crc32($ip));
    }

    // ------------------------------------------------------------------
    // What Forge does to a server
    // ------------------------------------------------------------------

    public function authorize(string $user, string $publicKey): void
    {
        $this->authorizedKeys[$user][] = $publicKey;
    }

    public function deauthorize(string $user, string $publicKey): void
    {
        $this->authorizedKeys[$user] = array_values(array_diff($this->authorizedKeys[$user] ?? [], [$publicKey]));
    }

    public function accepts(string $user, string $publicKey): bool
    {
        return in_array($publicKey, $this->authorizedKeys[$user] ?? [], true);
    }

    public function createDatabase(string $name): void
    {
        $this->databases[$name] = ['tables' => [], 'views' => [], 'routines' => [], 'triggers' => [], 'events' => []];
    }

    public function dropDatabase(string $name): void
    {
        unset($this->databases[$name]);
    }

    /** @param  array<int, string>  $databases */
    public function createMysqlUser(string $name, string $password, array $databases): void
    {
        $this->mysqlUsers[$name] = ['password' => $password, 'databases' => $databases];
    }

    public function dropMysqlUser(string $name): void
    {
        unset($this->mysqlUsers[$name]);
    }

    public function installSite(string $name, string $user, bool $zeroDowntime, string $php, bool $installed, string $env): FakeSite
    {
        return $this->sites[$name] = new FakeSite($this, $name, $user, $zeroDowntime, $php, $installed, $env);
    }

    public function removeSite(string $name): void
    {
        unset($this->sites[$name]);
    }

    public function site(string $name): ?FakeSite
    {
        return $this->sites[$name] ?? null;
    }

    /** The site Nginx answers with for a request to $host: by its name or one of its alias domains. */
    public function serving(string $host): ?FakeSite
    {
        return $this->sites[$host]
            ?? array_find($this->sites, fn (FakeSite $site) => in_array($host, $site->aliases, true));
    }

    // ------------------------------------------------------------------
    // What tests ask
    // ------------------------------------------------------------------

    /** @return array<int, array{seq: int, user: string, kind: string, script: string, exit: int, output: string}> */
    public function scripts(?string $kind = null, int $sinceSeq = 0): array
    {
        return array_values(array_filter(
            $this->scripts,
            fn (array $script) => $script['seq'] >= $sinceSeq && ($kind === null || $script['kind'] === $kind || str_starts_with($script['kind'], $kind.'.')),
        ));
    }

    /** Every SQL statement sent to this server's MySQL, in order. */
    public function sql(int $sinceSeq = 0): array
    {
        return array_merge(...array_map(
            fn (array $script) => self::statements(self::sqlOf($script['script'])),
            $this->scripts('mysql.query', $sinceSeq),
        ), ...[[]]);
    }

    /** @return array<string, array{rows: int, checksum: string}> */
    public function tables(string $database): array
    {
        return $this->databases[$database]['tables'] ?? [];
    }

    // ------------------------------------------------------------------
    // The interpreter
    // ------------------------------------------------------------------

    /**
     * Run a script as $user.
     *
     * @return array{kind: string, exit: int, output: string, error: string}
     */
    public function run(string $user, string $script): array
    {
        $ok = fn (string $kind, string $output = '') => ['kind' => $kind, 'exit' => 0, 'output' => $output, 'error' => ''];
        $fail = fn (string $kind, string $error, int $exit = 1, string $output = '') => ['kind' => $kind, 'exit' => $exit, 'output' => $output, 'error' => $error];

        if ($script === 'echo fm-ok') {
            return $ok('reachable', "fm-ok\n");
        }

        // ---- application -------------------------------------------------
        if (preg_match("/^test -f '([^']+)\/artisan' && test -f '\\1\/vendor\/autoload\.php'$/", $script, $m)) {
            $site = $this->siteAt($m[1]);

            return $site && $site->installed && $site->appPath() === $m[1] ? $ok('app.exists') : $fail('app.exists', '');
        }

        if (preg_match("/^cd '([^']+)'\n(.+)$/s", $script, $m)) {
            return $this->inSite($user, $m[1], $m[2]);
        }

        if (preg_match("/^root='([^']+)'\nfor p in \/proc\/\[0-9\]\*; do\n/", $script, $m)) {
            $site = $this->siteAt($m[1]);

            if ($site && $site->user !== $user) {
                // Another user's processes are not readable through /proc/*/cwd.
                return $ok('app.running');
            }

            return $ok('app.running', $site ? implode('', array_map(fn (string $line) => $line."\n", [...$site->daemons, ...$site->running])) : '');
        }

        // ---- supervisor --------------------------------------------------
        if (preg_match('/^cat \/etc\/supervisor\/conf\.d\/daemon-(\d+)\.conf 2>\/dev\/null$/', $script, $m)) {
            return isset($this->supervisor[(int) $m[1]])
                ? $ok('supervisor.read', $this->supervisor[(int) $m[1]])
                : $fail('supervisor.read', '');
        }

        // ---- mysql -------------------------------------------------------
        if (preg_match('/^umask 077\ncat > "\$HOME\/(\.fm-[a-z0-9]{16}\.cnf)" <<\'(FM_EOF_[A-Z0-9]{12})\'\n(.*)\n\2$/s', $script, $m)) {
            $this->home[$user][$m[1]] = self::parseClientFile($m[3]);

            return $ok('mysql.open');
        }

        if (preg_match('/^rm -f "\$HOME\/(\.fm-[a-z0-9]{16}\.cnf)"$/', $script, $m)) {
            unset($this->home[$user][$m[1]]);

            return $ok('mysql.close');
        }

        if (preg_match("/^mysqldump --help 2>\/dev\/null \| grep -[qc] -- '--set-gtid-purged'( >\/dev\/null)?$/", $script)) {
            return $this->mysqldumpHasGtidFlag ? $ok('mysql.gtid-check') : $fail('mysql.gtid-check', '');
        }

        if (preg_match('/^mysql --defaults-extra-file="\$HOME\/(\.fm-[a-z0-9]{16}\.cnf)" --batch --skip-column-names --default-character-set=utf8mb4 \'([^\']*)\' <<\'(FM_SQL_[A-Z0-9]{12})\'\n(.*)\n\3$/s', $script, $m)) {
            if ($error = $this->mysqlDenies($user, $m[1], $m[2])) {
                return $fail('mysql.query', $error);
            }

            [$output, $error] = $this->query($m[2], $m[4]);

            return $error ? $fail('mysql.query', $error, 1, $output) : $ok('mysql.query', $output);
        }

        if (preg_match('/^(mysqldump --defaults-extra-file=.+ \| gzip -c) > \/dev\/null$/', $script, $m)) {
            $dump = $this->dump($user, $m[1]);

            if (! in_array('--no-data', $dump['flags'] ?? [], true)) {
                throw new LogicException('FakeServer: a dump thrown away to /dev/null is expected to be a --no-data dry run: '.$script);
            }

            return $dump['error'] ? $fail('mysql.dry-run-dump', $dump['error'], 2) : $ok('mysql.dry-run-dump');
        }

        if (preg_match('/^umask 077\nmkdir -p "\$HOME\/forge-migrator"\n(mysqldump --defaults-extra-file=.+ \| gzip -c) > "\$HOME\/(forge-migrator\/[^"\/]+\.sql\.gz)"\nls -lh "\$HOME\/\2"$/', $script, $m)) {
            $dump = $this->dump($user, $m[1]);

            if ($dump['error']) {
                return $fail('mysql.dump-to-file', $dump['error'], 2);
            }

            $this->home[$user][$m[2]] = ['database' => $dump['database'], 'tables' => $dump['tables']];

            return $ok('mysql.dump-to-file', "-rw------- 1 {$user} {$user} 1.4M Dec  6 12:00 /home/{$user}/{$m[2]}\n");
        }

        // ---- redis -------------------------------------------------------
        $lines = explode("\n", $script);

        if (end($lines) === 'true' && count($lines) > 1) {
            $output = '';

            foreach (array_slice($lines, 0, -1) as $line) {
                if (! preg_match("/^redis-cli -n (\d+) --scan --pattern ('.*') 2>&1 \| (?:head -n 3|sed -n '1,3p')$/", $line, $m)) {
                    throw new LogicException("FakeServer {$this->name}: unrecognised script as {$user}:\n{$script}");
                }

                $output .= implode('', array_map(fn (string $key) => $key."\n", array_slice($this->redisKeys((int) $m[1], self::unquote($m[2])), 0, 3)));
            }

            return $ok('redis.scan', $output);
        }

        if ($lines[0] === 'removed=0' && end($lines) === 'echo "FM_REMOVED:$removed"') {
            return $ok('redis.purge', 'FM_REMOVED:'.$this->purgeRedis(array_slice($lines, 1, -1), $user, $script)."\n");
        }

        throw new LogicException("FakeServer {$this->name}: unrecognised script as {$user}:\n{$script}");
    }

    /** @return array{kind: string, exit: int, output: string, error: string} */
    private function inSite(string $user, string $path, string $command): array
    {
        $ok = fn (string $kind, string $output = '') => ['kind' => $kind, 'exit' => 0, 'output' => $output, 'error' => ''];
        $fail = fn (string $kind, string $error, int $exit = 1, string $output = '') => ['kind' => $kind, 'exit' => $exit, 'output' => $output, 'error' => $error];

        $site = $this->siteAt($path);

        if (! $site || ! $site->hasDirectory($path)) {
            return $fail('app.cd', "bash: line 3: cd: {$path}: No such file or directory");
        }

        // Only the site's own user (or root) may work in its directory.
        if ($user !== $site->user && $user !== 'root') {
            return $fail('app.cd', "bash: line 3: cd: {$path}: Permission denied");
        }

        if ($command === 'git rev-parse HEAD 2>/dev/null') {
            return $site->commit ? $ok('app.commit', $site->commit."\n") : $fail('app.commit', '', 128);
        }

        if (preg_match("#^mkdir -p -- '([^']+)'\nprintf '%s' '([^']+)' > '([^']+)'$#", $command, $m)) {
            $site->published[$m[3]] = $m[2];

            return $ok('app.publish');
        }

        if (preg_match("#^rm -f -- '([^']+)'\nrmdir -- '[^']+' 2>/dev/null \|\| true$#", $command, $m)) {
            unset($site->published[$m[1]]);

            return $ok('app.unpublish');
        }

        if (str_contains($command, 'git ls-files --others')) {
            return $ok('app.untracked', implode('', array_map(fn (string $file) => $file."\n", $site->untracked)));
        }

        if (preg_match('/^(php[\d.]*) artisan (.+) 2>&1$/', $command, $m)) {
            if ($m[1] !== $site->php) {
                return $fail('app.artisan', '', 127, "bash: line 4: {$m[1]}: command not found\n");
            }

            if (! $site->installed) {
                return $fail('app.artisan', '', 1, "Could not open input file: artisan\n");
            }

            [$exit, $output] = $site->artisan($m[2]);

            return ['kind' => 'app.artisan', 'exit' => $exit, 'output' => $output, 'error' => ''];
        }

        if (preg_match('/^(php[\d.]*) <<\'(FM_PHP_[A-Z0-9]{12})\'\n(.*)\n\2$/s', $command, $m)) {
            if ($m[1] !== $site->php) {
                return $fail('app.php', "bash: line 4: {$m[1]}: command not found", 127);
            }

            try {
                token_get_all($m[3], TOKEN_PARSE);
            } catch (ParseError $e) {
                return $fail('app.php', '', 255, "PHP Parse error: {$e->getMessage()} in Standard input code on line {$e->getLine()}\n");
            }

            if (! $site->installed) {
                return $fail('app.php', '', 255, "PHP Warning:  require(vendor/autoload.php): Failed to open stream: No such file or directory in Standard input code on line 3\n");
            }

            [$kind, $data] = match (true) {
                str_contains($m[3], "'maintenance_driver'") => ['app.inspect', $site->inspect()],
                str_contains($m[3], "'pending_migrations'") => ['app.health', $site->health()],
                (bool) preg_match("/base64_decode\('([A-Za-z0-9+\/=]+)'\)/", $m[3], $encoded) => ['app.queue-sizes', $site->queueSizes(json_decode(base64_decode($encoded[1]), true))],
                default => throw new LogicException("FakeServer {$this->name}: unrecognised PHP script:\n{$m[3]}"),
            };

            return $ok($kind, "\nFM_JSON:".json_encode($data)."\n");
        }

        throw new LogicException("FakeServer {$this->name}: unrecognised command in {$path} as {$user}:\n{$command}");
    }

    private function siteAt(string $path): ?FakeSite
    {
        foreach ($this->sites as $site) {
            if ($path === $site->root() || str_starts_with($path, $site->root().'/')) {
                return $site;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // MySQL
    // ------------------------------------------------------------------

    /** @return array{user: string, password: string, host: string, port: int} */
    private static function parseClientFile(string $content): array
    {
        $lines = explode("\n", $content);

        if (array_shift($lines) !== '[client]') {
            throw new LogicException("FakeServer: a MySQL client file must start with [client]:\n{$content}");
        }

        $values = [];

        foreach ($lines as $line) {
            if (! preg_match('/^(user|password|host|port)=(.*)$/', $line, $m)) {
                throw new LogicException("FakeServer: unexpected line in a MySQL client file: {$line}");
            }

            // Option-file quoting: a double-quoted value with \\ and \" escapes.
            $values[$m[1]] = preg_match('/^"(.*)"$/s', $m[2], $quoted) ? stripcslashes($quoted[1]) : $m[2];
        }

        return ['user' => $values['user'] ?? '', 'password' => $values['password'] ?? '', 'host' => $values['host'] ?? '', 'port' => (int) ($values['port'] ?? 0)];
    }

    /** Why MySQL refuses this login, or null. */
    private function mysqlDenies(string $unixUser, string $file, string $database): ?string
    {
        $client = $this->home[$unixUser][$file] ?? null;

        if (! $client) {
            return "mysql: [ERROR] Could not open required defaults file: /home/{$unixUser}/{$file}";
        }

        if (! in_array($client['host'], ['127.0.0.1', 'localhost'], true) || $client['port'] !== 3306) {
            return "ERROR 2003 (HY000): Can't connect to MySQL server on '{$client['host']}:{$client['port']}' (111)";
        }

        $account = $this->mysqlUsers[$client['user']] ?? null;

        if (! $account || $account['password'] !== $client['password']) {
            return "ERROR 1045 (28000): Access denied for user '{$client['user']}'@'localhost' (using password: ".($client['password'] === '' ? 'NO' : 'YES').')';
        }

        if (! isset($this->databases[$database])) {
            return "ERROR 1049 (42000): Unknown database '{$database}'";
        }

        if (! in_array('*', $account['databases'], true) && ! in_array($database, $account['databases'], true)) {
            return "ERROR 1044 (42000): Access denied for user '{$client['user']}'@'localhost' to database '{$database}'";
        }

        return null;
    }

    private static function sqlOf(string $script): string
    {
        return preg_match('/<<\'(FM_SQL_[A-Z0-9]{12})\'\n(.*)\n\1$/s', $script, $m) ? $m[2] : '';
    }

    /** @return array<int, string> */
    private static function statements(string $sql): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/;\s*(\n|$)/', $sql))));
    }

    /** @return array{0: string, 1: ?string} output and error */
    private function query(string $database, string $sql): array
    {
        $output = '';
        $tables = &$this->databases[$database]['tables'];
        $views = &$this->databases[$database]['views'];
        $routines = &$this->databases[$database]['routines'];
        $name = '`((?:[^`]|``)+)`';

        foreach (self::statements($sql) as $statement) {
            switch (true) {
                case $statement === 'SELECT VERSION(), @@server_uuid, @@hostname':
                    $output .= "{$this->mysqlVersion}\t{$this->mysqlUuid}\t{$this->name}\n";
                    break;

                case (bool) preg_match("/^SELECT table_name FROM information_schema\.tables WHERE table_schema = DATABASE\(\) AND table_type = '(BASE TABLE|VIEW)' ORDER BY table_name$/", $statement, $m):
                    $names = $m[1] === 'VIEW' ? $views : array_keys($tables);
                    sort($names);
                    $output .= implode('', array_map(fn (string $table) => $table."\n", $names));
                    break;

                case (bool) preg_match("/^SELECT '(views|triggers|routines|events)', COUNT\(\*\) FROM information_schema\.\\1 WHERE (?:table|trigger|routine|event)_schema = DATABASE\(\)$/", $statement, $m):
                    $output .= $m[1]."\t".count($this->databases[$database][$m[1]] ?? [])."\n";
                    break;

                case $statement === 'SELECT event_name FROM information_schema.events WHERE event_schema = DATABASE()':
                    $output .= implode('', array_map(fn (string $event) => $event."\n", $this->databases[$database]['events'] ?? []));
                    break;

                case (bool) preg_match("/^DROP EVENT IF EXISTS {$name}$/", $statement, $m):
                    $this->databases[$database]['events'] = array_values(array_diff($this->databases[$database]['events'] ?? [], [str_replace('``', '`', $m[1])]));
                    break;

                case $statement === 'SELECT routine_type, routine_name FROM information_schema.routines WHERE routine_schema = DATABASE()':
                    $output .= implode('', array_map(fn (array $routine) => $routine[0]."\t".$routine[1]."\n", $routines));
                    break;

                case $statement === 'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()':
                    $output .= (array_sum(array_column($tables, 'rows')) * 512)."\n";
                    break;

                case (bool) preg_match("/^SELECT '((?:[^'\\\\]|\\\\.)*)', COUNT\(\*\) FROM {$name}$/", $statement, $m):
                    $table = str_replace('``', '`', $m[2]);

                    if (! isset($tables[$table])) {
                        return [$output, "ERROR 1146 (42S02) at line 1: Table '{$database}.{$table}' doesn't exist"];
                    }

                    $output .= stripslashes($m[1])."\t".$tables[$table]['rows']."\n";
                    break;

                case (bool) preg_match("/^CHECKSUM TABLE ({$name}(?:, {$name})*)$/", $statement, $m):
                    preg_match_all("/{$name}/", $m[1], $all);

                    foreach ($all[1] as $table) {
                        $table = str_replace('``', '`', $table);
                        $output .= "{$database}.{$table}\t".($tables[$table]['checksum'] ?? 'NULL')."\n";
                    }
                    break;

                case (bool) preg_match('/^SET FOREIGN_KEY_CHECKS = [01]$/', $statement):
                    break;

                case (bool) preg_match("/^DROP VIEW IF EXISTS {$name}$/", $statement, $m):
                    $views = array_values(array_diff($views, [str_replace('``', '`', $m[1])]));
                    break;

                case (bool) preg_match("/^DROP TABLE (IF EXISTS )?{$name}$/", $statement, $m):
                    unset($tables[str_replace('``', '`', $m[2])]);

                    // MySQL drops a table's triggers with it.
                    if ($tables === []) {
                        $this->databases[$database]['triggers'] = [];
                    }
                    break;

                case (bool) preg_match("/^DROP (PROCEDURE|FUNCTION) IF EXISTS {$name}$/", $statement, $m):
                    $routines = array_values(array_filter($routines, fn (array $routine) => $routine !== [$m[1], str_replace('``', '`', $m[2])]));
                    break;

                case (bool) preg_match("/^CREATE TABLE {$name} \(id INT PRIMARY KEY\)$/", $statement, $m):
                    $tables[$m[1]] = ['rows' => 0, 'checksum' => '0'];
                    break;

                case (bool) preg_match("/^INSERT INTO {$name} VALUES \(1\)$/", $statement, $m):
                    $tables[$m[1]]['rows']++;
                    break;

                default:
                    throw new LogicException("FakeServer {$this->name}: unrecognised SQL: {$statement}");
            }
        }

        return [$output, null];
    }

    /**
     * Interpret the dump pipeline RemoteMysql builds.
     *
     * @return array{error: ?string, database?: string, flags?: array<int, string>, tables?: array<string, array{rows: int, checksum: string}>, views?: array<int, string>, routines?: array<int, array{0: string, 1: string}>}
     */
    public function dump(string $unixUser, string $command): array
    {
        $pattern = '/^mysqldump --defaults-extra-file="\$HOME\/(\.fm-[a-z0-9]{16}\.cnf)" ((?:--[a-z-]+(?:=[A-Za-z0-9]+)? )+)\'([^\']+)\' \| sed -E \'[^\']+\' \| gzip -c$/';

        if (! preg_match($pattern, $command, $m)) {
            throw new LogicException("FakeServer {$this->name}: unrecognised dump command:\n{$command}");
        }

        $flags = explode(' ', trim($m[2]));

        foreach (['--single-transaction', '--routines', '--triggers', '--no-tablespaces'] as $needed) {
            if (! in_array($needed, $flags, true)) {
                throw new LogicException("FakeServer {$this->name}: the dump is expected to use {$needed}: {$command}");
            }
        }

        if (in_array('--set-gtid-purged=OFF', $flags, true) && ! $this->mysqldumpHasGtidFlag) {
            return ['error' => "mysqldump: unknown variable 'set-gtid-purged=OFF'"];
        }

        if ($error = $this->mysqlDenies($unixUser, $m[1], $m[3])) {
            return ['error' => str_replace('mysql: ', 'mysqldump: ', $error)];
        }

        $noData = in_array('--no-data', $flags, true);

        return [
            'error' => null,
            'database' => $m[3],
            'flags' => $flags,
            'tables' => $noData ? [] : $this->databases[$m[3]]['tables'],
            'views' => $this->databases[$m[3]]['views'],
            'routines' => $this->databases[$m[3]]['routines'],
            'triggers' => in_array('--triggers', $flags, true) ? ($this->databases[$m[3]]['triggers'] ?? []) : [],
            'events' => in_array('--events', $flags, true) ? ($this->databases[$m[3]]['events'] ?? []) : [],
        ];
    }

    /**
     * Interpret the import pipeline RemoteMysql builds, loading $dump.
     *
     * @param  array<string, mixed>  $dump  what dump() returned
     */
    public function import(string $unixUser, string $command, array $dump): ?string
    {
        if (! preg_match('/^gunzip -c \| mysql --defaults-extra-file="\$HOME\/(\.fm-[a-z0-9]{16}\.cnf)" --default-character-set=utf8mb4 \'([^\']+)\'$/', $command, $m)) {
            throw new LogicException("FakeServer {$this->name}: unrecognised import command:\n{$command}");
        }

        if ($error = $this->mysqlDenies($unixUser, $m[1], $m[2])) {
            return $error;
        }

        // A dump recreates the tables it holds and leaves any others alone.
        $this->databases[$m[2]]['tables'] = $dump['tables'] + $this->databases[$m[2]]['tables'];
        $this->databases[$m[2]]['views'] = array_values(array_unique([...$this->databases[$m[2]]['views'], ...$dump['views']]));
        $this->databases[$m[2]]['routines'] = array_values(array_unique([...$this->databases[$m[2]]['routines'], ...$dump['routines']], SORT_REGULAR));
        $this->databases[$m[2]]['triggers'] = array_values(array_unique([...($this->databases[$m[2]]['triggers'] ?? []), ...($dump['triggers'] ?? [])]));
        $this->databases[$m[2]]['events'] = array_values(array_unique([...($this->databases[$m[2]]['events'] ?? []), ...($dump['events'] ?? [])]));

        return null;
    }

    // ------------------------------------------------------------------
    // Redis
    // ------------------------------------------------------------------

    /** @return array<int, string> */
    private function redisKeys(int $database, string $pattern): array
    {
        return self::keysMatching($this->redis[$database] ?? [], $pattern);
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<int, string>
     */
    private static function keysMatching(array $keys, string $pattern): array
    {
        if (! str_ends_with($pattern, '*')) {
            throw new LogicException("FakeServer: expected a prefix pattern ending in *, got {$pattern}");
        }

        // The prefix arrives glob-escaped; undo that to compare literally.
        $prefix = preg_replace('/\\\\(.)/', '$1', substr($pattern, 0, -1));

        if ($prefix === '') {
            throw new LogicException('FakeServer: a Redis scan with an empty prefix would match every site\'s keys.');
        }

        return array_values(array_filter($keys, fn (string $key) => str_starts_with($key, $prefix)));
    }

    /** @param  array<int, string>  $lines */
    private function purgeRedis(array $lines, string $user, string $script): int
    {
        $removed = 0;
        $cli = "redis-cli -h ('[^']+') -p 6379 -n (\d+)";

        for ($i = 0; $i < count($lines); $i++) {
            $line = $lines[$i];

            if (preg_match("/^REDISCLI_AUTH=\\$\(cat <<'(FM_RD_[A-Z0-9]{12})'$/", $line, $m)) {
                // Password, closing marker, ")" and the export.
                if (($lines[$i + 2] ?? null) !== $m[1] || ($lines[$i + 3] ?? null) !== ')' || ($lines[$i + 4] ?? null) !== 'export REDISCLI_AUTH') {
                    throw new LogicException("FakeServer {$this->name}: malformed Redis password block:\n{$script}");
                }

                $i += 4;

                continue;
            }

            if (preg_match("/^count=\\$\({$cli} --scan --pattern ('.*') \| wc -l\)$/", $line, $m)) {
                $host = self::unquote($m[1]);
                $database = (int) $m[2];
                $pattern = self::unquote($m[3]);
                $unlink = "redis-cli -h {$m[1]} -p 6379 -n {$database} --scan --pattern {$m[3]} | xargs -r -d '\\n' -n 500 redis-cli -h {$m[1]} -p 6379 -n {$database} unlink > /dev/null";

                if (($lines[$i + 1] ?? null) !== $unlink || ($lines[$i + 2] ?? null) !== 'removed=$((removed + count))') {
                    throw new LogicException("FakeServer {$this->name}: unexpected Redis purge script:\n{$script}");
                }

                if (in_array($host, ['127.0.0.1', 'localhost'], true)) {
                    $keys = $this->redisKeys($database, $pattern);
                    $this->redis[$database] = array_values(array_diff($this->redis[$database] ?? [], $keys));
                } elseif ($remote = $this->reachableRedis[$host] ?? null) {
                    $keys = self::keysMatching($remote->databases[$database] ?? [], $pattern);
                    $remote->databases[$database] = array_values(array_diff($remote->databases[$database] ?? [], $keys));
                } else {
                    throw new LogicException("FakeServer {$this->name}: nothing is known about a Redis at {$host}; give the server one in \$reachableRedis.");
                }

                $removed += count($keys);
                $i += 2;

                continue;
            }

            throw new LogicException("FakeServer {$this->name}: unexpected line in a Redis purge script as {$user}: {$line}");
        }

        return $removed;
    }

    /** Undo escapeshellarg() for a single argument. */
    public static function unquote(string $argument): string
    {
        if (! preg_match("/^'(.*)'$/s", $argument, $m)) {
            throw new LogicException("FakeServer: expected a single-quoted shell argument, got {$argument}");
        }

        return str_replace("'\\''", "'", $m[1]);
    }
}

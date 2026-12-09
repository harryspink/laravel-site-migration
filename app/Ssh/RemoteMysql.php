<?php

namespace App\Ssh;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * One MySQL database on one server, reached through the mysql client over SSH.
 *
 * Credentials are written to a private (0600) client file on the server
 * and passed with --defaults-extra-file, so the password is never on a
 * command line. Call open() before use and close() afterwards, or wrap
 * the work in using().
 */
class RemoteMysql
{
    private ?string $configFile = null;

    /**
     * @param  array{database: string, username: string, password: ?string, host?: ?string, port?: int|string|null}  $credentials
     */
    public function __construct(
        private readonly SshConnection $ssh,
        private readonly array $credentials,
    ) {}

    public function database(): string
    {
        return $this->credentials['database'];
    }

    public function connection(): SshConnection
    {
        return $this->ssh;
    }

    /**
     * @template T
     *
     * @param  callable(self): T  $callback
     * @return T
     */
    public function using(callable $callback): mixed
    {
        $this->open();

        try {
            return $callback($this);
        } finally {
            $this->close();
        }
    }

    public function open(): void
    {
        if ($this->configFile) {
            return;
        }

        $file = '.fm-'.Str::lower(Str::random(16)).'.cnf';
        $marker = 'FM_EOF_'.Str::upper(Str::random(12));

        $host = $this->credentials['host'] ?? null;
        $host = in_array($host, [null, '', 'localhost'], true) ? '127.0.0.1' : $host;

        $lines = [
            '[client]',
            'user='.self::quoteOption($this->credentials['username']),
            'password='.self::quoteOption((string) ($this->credentials['password'] ?? '')),
            'host='.self::quoteOption($host),
            'port='.(int) ($this->credentials['port'] ?? 3306 ?: 3306),
        ];

        $this->ssh->run(implode("\n", [
            'umask 077',
            "cat > \"\$HOME/{$file}\" <<'{$marker}'",
            ...$lines,
            $marker,
        ]));

        $this->configFile = $file;
    }

    public function close(): void
    {
        if (! $this->configFile) {
            return;
        }

        $file = $this->configFile;
        $this->configFile = null;

        $this->ssh->tryRun("rm -f \"\$HOME/{$file}\"");
    }

    /**
     * Run SQL and return rows as lists of column values.
     *
     * @return array<int, array<int, string>>
     */
    public function query(string $sql, ?int $timeout = null): array
    {
        $marker = 'FM_SQL_'.Str::upper(Str::random(12));

        $result = $this->ssh->run(implode("\n", [
            $this->client('mysql').' --batch --skip-column-names --default-character-set=utf8mb4 '.escapeshellarg($this->database())." <<'{$marker}'",
            $sql,
            $marker,
        ]), $timeout);

        return array_map(fn (string $line) => explode("\t", $line), $result->lines());
    }

    /** @return array{version: string, server_uuid: string, hostname: string} */
    public function identity(): array
    {
        $row = $this->query('SELECT VERSION(), @@server_uuid, @@hostname;')[0] ?? [];

        return [
            'version' => $row[0] ?? '',
            'server_uuid' => $row[1] ?? '',
            'hostname' => $row[2] ?? '',
        ];
    }

    /** @return array<int, string> */
    public function tables(): array
    {
        return array_column($this->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name;"
        ), 0);
    }

    /** @return array<int, string> */
    public function views(): array
    {
        return array_column($this->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'VIEW' ORDER BY table_name;"
        ), 0);
    }

    /**
     * Exact row count and checksum for every table. Two fingerprints of the
     * same database are equal only if nothing was written in between.
     *
     * @return array<string, array{rows: int, checksum: string}>
     */
    public function fingerprint(?int $timeout = null): array
    {
        $tables = $this->tables();

        if ($tables === []) {
            return [];
        }

        $counts = implode("\n", array_map(
            fn (string $table) => 'SELECT '.self::quoteString($table).', COUNT(*) FROM '.self::quoteIdentifier($table).';',
            $tables,
        ));

        $fingerprint = [];

        foreach ($this->query($counts, $timeout) as [$table, $rows]) {
            $fingerprint[$table] = ['rows' => (int) $rows, 'checksum' => ''];
        }

        $checksums = 'CHECKSUM TABLE '.implode(', ', array_map(self::quoteIdentifier(...), $tables)).';';

        foreach ($this->query($checksums, $timeout) as $row) {
            $table = Str::after($row[0] ?? '', '.');

            if (isset($fingerprint[$table])) {
                $fingerprint[$table]['checksum'] = (string) ($row[1] ?? '');
            }
        }

        ksort($fingerprint);

        return $fingerprint;
    }

    /**
     * How many views, triggers, routines and scheduled events the database
     * has: the things a dump can lose without a single row going missing.
     *
     * @return array{views: int, triggers: int, routines: int, events: int}
     */
    public function objects(): array
    {
        $rows = $this->query(implode("\n", [
            "SELECT 'views', COUNT(*) FROM information_schema.views WHERE table_schema = DATABASE();",
            "SELECT 'triggers', COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE();",
            "SELECT 'routines', COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE();",
            "SELECT 'events', COUNT(*) FROM information_schema.events WHERE event_schema = DATABASE();",
        ]));

        $counts = ['views' => 0, 'triggers' => 0, 'routines' => 0, 'events' => 0];

        foreach ($rows as $row) {
            if (isset($counts[$row[0] ?? ''])) {
                $counts[$row[0]] = (int) ($row[1] ?? 0);
            }
        }

        return $counts;
    }

    /** Drop every table, view, routine and event, leaving an empty schema to import into. */
    public function emptySchema(): void
    {
        $statements = ['SET FOREIGN_KEY_CHECKS = 0;'];

        foreach ($this->views() as $view) {
            $statements[] = 'DROP VIEW IF EXISTS '.self::quoteIdentifier($view).';';
        }

        foreach ($this->tables() as $table) {
            $statements[] = 'DROP TABLE IF EXISTS '.self::quoteIdentifier($table).';';
        }

        $routines = $this->query(
            'SELECT routine_type, routine_name FROM information_schema.routines WHERE routine_schema = DATABASE();'
        );

        foreach ($routines as [$type, $name]) {
            if (in_array($type, ['PROCEDURE', 'FUNCTION'], true)) {
                $statements[] = "DROP {$type} IF EXISTS ".self::quoteIdentifier($name).';';
            }
        }

        foreach (array_column($this->query('SELECT event_name FROM information_schema.events WHERE event_schema = DATABASE();'), 0) as $event) {
            $statements[] = 'DROP EVENT IF EXISTS '.self::quoteIdentifier($event).';';
        }

        $statements[] = 'SET FOREIGN_KEY_CHECKS = 1;';

        $this->query(implode("\n", $statements));

        if ($this->tables() !== [] || $this->views() !== []) {
            throw new RuntimeException("Could not empty the database {$this->database()} on {$this->ssh->label()}.");
        }
    }

    /** Prove this user can create and drop tables here. */
    public function scratchTest(): void
    {
        $table = '_fm_scratch_'.Str::lower(Str::random(8));

        $this->query(implode("\n", [
            'CREATE TABLE '.self::quoteIdentifier($table).' (id INT PRIMARY KEY);',
            'INSERT INTO '.self::quoteIdentifier($table).' VALUES (1);',
            'DROP TABLE '.self::quoteIdentifier($table).';',
        ]));
    }

    /** Run the real dump command with --no-data, to surface privilege problems early. */
    public function dryRunDump(): void
    {
        $this->ssh->run($this->dumpCommand(noData: true).' > /dev/null', 300);
    }

    /** Whether the server's mysqldump is MySQL's (it knows --set-gtid-purged) rather than MariaDB's. */
    public function dumpSupportsGtidFlag(): bool
    {
        // grep -c reads to the end. grep -q would stop at the first match, mysqldump
        // would die of SIGPIPE, and under pipefail that reads as "not supported".
        return $this->ssh->tryRun("mysqldump --help 2>/dev/null | grep -c -- '--set-gtid-purged' >/dev/null")->successful();
    }

    /**
     * The dump pipeline, as a remote shell command without secrets:
     * consistent snapshot, DEFINER clauses removed, gzip-compressed.
     */
    public function dumpCommand(bool $noData = false, ?bool $gtidFlag = null): string
    {
        $this->assertOpen();

        $flags = [
            '--single-transaction',
            '--quick',
            '--no-tablespaces',
            '--routines',
            '--triggers',
            '--events',
            '--hex-blob',
            '--default-character-set=utf8mb4',
        ];

        if ($gtidFlag ?? $this->dumpSupportsGtidFlag()) {
            $flags[] = '--set-gtid-purged=OFF';
        }

        if ($noData) {
            $flags[] = '--no-data';
        }

        // DEFINER names the source's MySQL user, which may not exist on the
        // target. Data lines start with INSERT and are left untouched.
        $stripDefiner = "sed -E '/^INSERT INTO/! s/DEFINER=`[^`]+`@`[^`]+`//g'";

        return $this->client('mysqldump').' '.implode(' ', $flags).' '.escapeshellarg($this->database())
            .' | '.$stripDefiner.' | gzip -c';
    }

    public function importCommand(): string
    {
        $this->assertOpen();

        return 'gunzip -c | '.$this->client('mysql').' --default-character-set=utf8mb4 '.escapeshellarg($this->database());
    }

    private function client(string $binary): string
    {
        $this->assertOpen();

        // --defaults-extra-file must be the first option.
        return $binary.' --defaults-extra-file="$HOME/'.$this->configFile.'"';
    }

    private function assertOpen(): void
    {
        if (! $this->configFile) {
            throw new RuntimeException('RemoteMysql is not open: call open() or using() first.');
        }
    }

    public static function quoteIdentifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    public static function quoteString(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    /** Quote a value for a MySQL option file. */
    private static function quoteOption(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}

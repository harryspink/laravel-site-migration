<?php

namespace Tests\Support;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use LogicException;

/**
 * The machines behind Process::fake().
 *
 * The tool reaches a server in two ways, and both end up here:
 *
 *   ssh … user@host 'bash -s'            a script on stdin      → FakeServer::run()
 *   bash -o pipefail -c "ssh … | ssh …"  a local pipeline       → copy between two FakeServers
 *
 * (plus ssh-keygen, for a site's new deploy key). The closure works for
 * Process::run() and Process::start() alike: it returns a finished result.
 *
 * Every script is checked with `bash -n` before it is interpreted, so a
 * script that would not even parse on a real server fails the test.
 */
class FakeServers
{
    /** @var array<string, FakeServer> by IP address */
    public array $servers = [];

    /** @var array<int, array<string, mixed>> local commands: pipelines and ssh-keygen */
    public array $local = [];

    /** Check every script with `bash -n` (when bash is available). */
    public bool $lint = true;

    /** @var array<string, array<int, callable>> */
    private array $before = [];

    /** @var array<string, array<int, callable>> */
    private array $after = [];

    /** @var array<int, array{kind: string, error: string, exit: int}> */
    private array $failures = [];

    public function __construct(public readonly Timeline $timeline) {}

    public static function install(Timeline $timeline): self
    {
        $fake = new self($timeline);

        Process::fake(fn (PendingProcess $process) => $fake->handle($process));

        return $fake;
    }

    public function add(FakeServer $server): FakeServer
    {
        return $this->servers[$server->ip] = $server;
    }

    public function server(string $ip): FakeServer
    {
        return $this->servers[$ip] ?? throw new LogicException("FakeServers: there is no server at {$ip}.");
    }

    // ------------------------------------------------------------------
    // Hooks for tests
    // ------------------------------------------------------------------

    /**
     * Call $callback just before a local pipeline of this kind runs
     * ("pipeline.copy", "pipeline.files").
     */
    public function before(string $kind, callable $callback): void
    {
        $this->before[$kind][] = $callback;
    }

    /**
     * Call $callback($server, $entry) after a script of this kind ran on a
     * server, or $callback() after a local pipeline of this kind.
     */
    public function after(string $kind, callable $callback): void
    {
        $this->after[$kind][] = $callback;
    }

    /** Make the next local pipeline of this kind fail without doing anything. */
    public function failNext(string $kind, string $error, int $exit = 1): void
    {
        $this->failures[] = ['kind' => $kind, 'error' => $error, 'exit' => $exit];
    }

    /** @var array<int, array{containing: string, error: string, exit: int}> */
    private array $scriptFailures = [];

    /**
     * Make the next script sent to any server that contains $containing fail
     * without doing anything, the way a command on the server would.
     */
    public function failNextScript(string $containing, string $error, int $exit = 1): void
    {
        $this->scriptFailures[] = ['containing' => $containing, 'error' => $error, 'exit' => $exit];
    }

    /** Local pipelines of one kind that ran. */
    public function pipelines(string $kind, int $sinceSeq = 0): array
    {
        return array_values(array_filter($this->local, fn (array $entry) => $entry['kind'] === $kind && $entry['seq'] >= $sinceSeq));
    }

    // ------------------------------------------------------------------
    // Process::fake()
    // ------------------------------------------------------------------

    public function handle(PendingProcess $process): mixed
    {
        $command = $process->command;

        if (is_array($command) && ($command[0] ?? null) === 'ssh') {
            return $this->ssh($command, (string) $process->input);
        }

        if (is_array($command) && array_slice($command, 0, 4) === ['bash', '-o', 'pipefail', '-c'] && count($command) === 5) {
            return $this->pipeline($command[4]);
        }

        if (is_array($command) && ($command[0] ?? null) === 'ssh-keygen') {
            return $this->keygen($command);
        }

        throw new LogicException('FakeServers: unexpected local command: '.(is_array($command) ? implode(' ', $command) : $command));
    }

    /** @param  array<int, string>  $command */
    private function ssh(array $command, string $input): mixed
    {
        $connection = $this->connection($command);

        if (array_pop($command) !== 'bash -s') {
            throw new LogicException('FakeServers: scripts are expected on stdin of `bash -s`: '.implode(' ', $command));
        }

        if (! preg_match('/^set -euo pipefail\n__fm_main\(\) \{\n(.*)\n\}\n__fm_main <\/dev\/null\n$/s', $input, $m)) {
            throw new LogicException("FakeServers: the script is not wrapped as expected:\n{$input}");
        }

        $script = $m[1];
        $seq = $this->timeline->add('ssh', ['host' => $connection['host'], 'user' => $connection['user'], 'script' => $script]);

        if ($connection['error']) {
            $this->timeline->amend($seq, ['kind' => 'refused', 'exit' => 255]);

            return Process::result(errorOutput: $connection['error'], exitCode: 255);
        }

        $this->lint($input);

        $server = $connection['server'];

        foreach ($this->scriptFailures as $index => $failure) {
            if (str_contains($script, $failure['containing'])) {
                unset($this->scriptFailures[$index]);

                $server->scripts[] = ['seq' => $seq, 'user' => $connection['user'], 'kind' => 'failed', 'script' => $script, 'exit' => $failure['exit'], 'output' => ''];
                $this->timeline->amend($seq, ['kind' => 'failed', 'exit' => $failure['exit']]);

                return Process::result(errorOutput: $failure['error'], exitCode: $failure['exit']);
            }
        }

        $result = $server->run($connection['user'], $script);

        $entry = ['seq' => $seq, 'user' => $connection['user'], 'kind' => $result['kind'], 'script' => $script, 'exit' => $result['exit'], 'output' => $result['output']];
        $server->scripts[] = $entry;
        $this->timeline->amend($seq, ['kind' => $result['kind'], 'exit' => $result['exit']]);

        foreach ($this->after[$result['kind']] ?? [] as $callback) {
            $callback($server, $entry);
        }

        return Process::result(output: $result['output'], errorOutput: $result['error'], exitCode: $result['exit']);
    }

    /**
     * Who an ssh command line connects to, and whether sshd lets it in.
     *
     * @param  array<int, string>  $command  ssh, its options, then user@host and optionally a remote command
     * @return array{host: string, user: string, server: ?FakeServer, error: ?string}
     */
    private function connection(array $command): array
    {
        $options = [];
        $keyPath = null;
        $port = 22;
        $target = null;

        for ($i = 1; $i < count($command); $i++) {
            match ($command[$i]) {
                '-i' => $keyPath = $command[++$i],
                '-p' => $port = (int) $command[++$i],
                '-o' => $options[] = $command[++$i],
                default => $target ??= $command[$i],
            };
        }

        if (! $target || ! str_contains($target, '@')) {
            throw new LogicException('FakeServers: no user@host in: '.implode(' ', $command));
        }

        // Without these ssh could stop and ask a question nobody is there to answer.
        foreach (['BatchMode=yes', 'IdentitiesOnly=yes'] as $needed) {
            if (! in_array($needed, $options, true)) {
                throw new LogicException("FakeServers: ssh is expected to run with -o {$needed}: ".implode(' ', $command));
            }
        }

        [$user, $host] = explode('@', $target, 2);
        $server = $this->servers[$host] ?? null;

        $error = match (true) {
            ! $server, $server->sshPort !== $port => "ssh: connect to host {$host} port {$port}: Connection timed out",
            ! $keyPath || ! is_file($keyPath) => "Warning: Identity file {$keyPath} not accessible: No such file or directory.\n{$target}: Permission denied (publickey).",
            ! $server->accepts($user, trim((string) @file_get_contents($keyPath.'.pub'))) => "{$target}: Permission denied (publickey).",
            default => null,
        };

        return ['host' => $host, 'user' => $user, 'server' => $server, 'error' => $error];
    }

    /** A local `ssh … | ssh …` pipeline between two servers. */
    private function pipeline(string $line): mixed
    {
        $this->lint($line);

        $sides = [[]];

        foreach (self::words($line) as $word) {
            if ($word === ['|', false]) {
                $sides[] = [];
            } else {
                $sides[count($sides) - 1][] = $word[0];
            }
        }

        if (count($sides) !== 2 || ($sides[0][0] ?? null) !== 'ssh' || ($sides[1][0] ?? null) !== 'ssh') {
            throw new LogicException("FakeServers: expected `ssh … | ssh …`, got:\n{$line}");
        }

        [$from, $to] = array_map(function (array $words) {
            $remote = array_pop($words);
            $connection = $this->connection($words);
            $inner = array_column(self::words($remote), 0);

            return $connection + ['remote' => $remote, 'inner' => $inner];
        }, $sides);

        $kind = match (true) {
            array_slice($from['inner'], 0, 4) === ['bash', '-o', 'pipefail', '-c'] && str_starts_with($from['inner'][4] ?? '', 'mysqldump ') => 'pipeline.copy',
            str_contains($from['remote'], 'tar -czf - -- ') && str_contains($to['remote'], 'tar -xzf - ') => 'pipeline.files',
            default => throw new LogicException("FakeServers: unrecognised pipeline:\n{$line}"),
        };

        $seq = $this->timeline->add('pipeline', ['kind' => $kind, 'from' => $from['host'], 'to' => $to['host'], 'line' => $line]);

        foreach ($this->before[$kind] ?? [] as $callback) {
            $callback();
        }

        [$exit, $error] = $this->runPipeline($kind, $from, $to, $seq);

        $this->local[] = ['seq' => $seq, 'kind' => $kind, 'from' => $from['host'], 'to' => $to['host'], 'line' => $line, 'exit' => $exit];
        $this->timeline->amend($seq, ['exit' => $exit]);

        foreach ($this->after[$kind] ?? [] as $callback) {
            $callback();
        }

        return Process::result(errorOutput: (string) $error, exitCode: $exit);
    }

    /** @return array{0: int, 1: ?string} exit code and error output */
    private function runPipeline(string $kind, array $from, array $to, int $seq): array
    {
        foreach ($this->failures as $index => $failure) {
            if ($failure['kind'] === $kind) {
                unset($this->failures[$index]);

                return [$failure['exit'], $failure['error']];
            }
        }

        foreach ([$from, $to] as $side) {
            if ($side['error']) {
                return [255, $side['error']];
            }
        }

        if ($kind === 'pipeline.files') {
            $from['server']->scripts[] = ['seq' => $seq, 'user' => $from['user'], 'kind' => 'pipeline.pack', 'script' => $from['remote'], 'exit' => 0, 'output' => ''];
            $to['server']->scripts[] = ['seq' => $seq, 'user' => $to['user'], 'kind' => 'pipeline.unpack', 'script' => $to['remote'], 'exit' => 0, 'output' => ''];

            return [0, null];
        }

        if (array_slice($to['inner'], 0, 4) !== ['bash', '-o', 'pipefail', '-c']) {
            throw new LogicException('FakeServers: the import side of a copy must run under pipefail: '.$to['remote']);
        }

        $dump = $from['server']->dump($from['user'], $from['inner'][4]);
        $from['server']->scripts[] = ['seq' => $seq, 'user' => $from['user'], 'kind' => 'pipeline.dump', 'script' => $from['inner'][4], 'exit' => $dump['error'] ? 2 : 0, 'output' => ''];

        if ($dump['error']) {
            return [2, $dump['error']];
        }

        if (in_array('--no-data', $dump['flags'], true)) {
            throw new LogicException('FakeServers: a copy must not dump with --no-data.');
        }

        $error = $to['server']->import($to['user'], $to['inner'][4], $dump);
        $to['server']->scripts[] = ['seq' => $seq, 'user' => $to['user'], 'kind' => 'pipeline.import', 'script' => $to['inner'][4], 'exit' => $error ? 1 : 0, 'output' => ''];

        return [$error ? 1 : 0, $error];
    }

    /**
     * ssh-keygen writes a private key and a .pub next to it; so does this.
     *
     * @param  array<int, string>  $command
     */
    private function keygen(array $command): mixed
    {
        $path = $command[array_search('-f', $command, true) + 1] ?? null;
        $comment = $command[array_search('-C', $command, true) + 1] ?? '';

        if (! $path || ! is_dir(dirname($path))) {
            return Process::result(errorOutput: "Saving key \"{$path}\" failed: No such file or directory", exitCode: 1);
        }

        $material = base64_encode(random_bytes(32));

        file_put_contents($path, "-----BEGIN OPENSSH PRIVATE KEY-----\n".chunk_split(base64_encode(random_bytes(96)), 70, "\n")."-----END OPENSSH PRIVATE KEY-----\n");
        file_put_contents($path.'.pub', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI{$material} {$comment}\n");

        $seq = $this->timeline->add('local', ['kind' => 'keygen', 'path' => $path]);
        $this->local[] = ['seq' => $seq, 'kind' => 'keygen', 'path' => $path, 'exit' => 0];

        return Process::result();
    }

    /**
     * Split a shell line into words, as bash would for the quoting
     * escapeshellarg() produces. Each word comes with whether any part of
     * it was quoted, which tells a bare | from a quoted one.
     *
     * @return array<int, array{0: string, 1: bool}>
     */
    private static function words(string $line): array
    {
        $words = [];
        $current = null;
        $quoted = false;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if ($char === "'") {
                $end = strpos($line, "'", $i + 1);

                if ($end === false) {
                    throw new LogicException("FakeServers: unbalanced quote in:\n{$line}");
                }

                $current .= substr($line, $i + 1, $end - $i - 1);
                $quoted = true;
                $i = $end;
            } elseif ($char === '\\' && $i + 1 < $length) {
                $current .= $line[++$i];
                $quoted = true;
            } elseif ($char === ' ') {
                if ($current !== null) {
                    $words[] = [$current, $quoted];
                    $current = null;
                    $quoted = false;
                }
            } else {
                $current .= $char;
            }
        }

        if ($current !== null) {
            $words[] = [$current, $quoted];
        }

        return $words;
    }

    /** Fail the test if bash itself would refuse to parse the script. */
    private function lint(string $script): void
    {
        static $available = null;

        if (! $this->lint || $available === false) {
            return;
        }

        $process = @proc_open(['bash', '-n'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            $available = false;

            return;
        }

        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new LogicException("FakeServers: bash cannot parse this script ({$errors}):\n{$script}");
        }
    }
}

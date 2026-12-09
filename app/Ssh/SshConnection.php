<?php

namespace App\Ssh;

use App\Support\KeepAlive;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * One server, one unix user, driven through the system `ssh` binary.
 *
 * Scripts are sent on stdin to `bash -s`, never as command-line arguments,
 * so nothing in them (credentials included) shows up in the server's
 * process list.
 */
class SshConnection
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $user,
        private readonly string $keyPath,
        private readonly string $knownHostsPath,
        private readonly int $connectTimeout = 15,
        private readonly int $defaultTimeout = 120,
    ) {}

    /**
     * Run a bash script on the server and return its result.
     *
     * The script runs with `set -euo pipefail`, inside a function whose
     * stdin is /dev/null: bash therefore reads the whole script before it
     * starts, and no command in it can swallow the lines that follow.
     *
     * @throws SshException when the script exits non-zero
     */
    public function run(string $script, ?int $timeout = null): SshResult
    {
        $result = $this->tryRun($script, $timeout);

        if ($result->failed()) {
            throw new SshException(
                sprintf(
                    'Command on %s@%s failed (exit %d): %s',
                    $this->user,
                    $this->host,
                    $result->exitCode,
                    trim($result->errorOutput) ?: trim($result->output) ?: 'no output',
                ),
                $result,
            );
        }

        return $result;
    }

    /** Like run(), but a non-zero exit is returned instead of thrown. */
    public function tryRun(string $script, ?int $timeout = null): SshResult
    {
        $wrapped = "set -euo pipefail\n__fm_main() {\n{$script}\n}\n__fm_main </dev/null\n";

        try {
            $result = KeepAlive::run(
                Process::timeout($timeout ?? $this->defaultTimeout)->input($wrapped),
                [...$this->baseCommand(), 'bash -s'],
            );
        } catch (ProcessTimedOutException $e) {
            throw new SshException(sprintf(
                'Command on %s@%s timed out after %ds.',
                $this->user,
                $this->host,
                $timeout ?? $this->defaultTimeout,
            ));
        }

        return new SshResult((int) $result->exitCode(), $result->output(), $result->errorOutput());
    }

    public function reachable(): bool
    {
        try {
            return $this->tryRun('echo fm-ok', 30)->trimmed() === 'fm-ok';
        } catch (SshException) {
            return false;
        }
    }

    /**
     * A local shell command that runs $remote on the server, for building
     * local pipelines (dump on one server piped into import on another).
     * $remote must not contain secrets: it is visible in process lists.
     */
    public function shellCommand(string $remote): string
    {
        return implode(' ', array_map('escapeshellarg', [...$this->baseCommand(), $remote]));
    }

    public function label(): string
    {
        return $this->user.'@'.$this->host;
    }

    /** @return array<int, string> */
    private function baseCommand(): array
    {
        File::ensureDirectoryExists(dirname($this->knownHostsPath), 0700);

        return [
            'ssh',
            '-i', $this->keyPath,
            '-p', (string) $this->port,
            '-o', 'BatchMode=yes',
            '-o', 'IdentitiesOnly=yes',
            '-o', 'StrictHostKeyChecking=accept-new',
            '-o', 'UserKnownHostsFile='.$this->knownHostsPath,
            '-o', 'ConnectTimeout='.$this->connectTimeout,
            '-o', 'ServerAliveInterval=15',
            '-o', 'ServerAliveCountMax=4',
            '-o', 'LogLevel=ERROR',
            $this->user.'@'.$this->host,
        ];
    }
}

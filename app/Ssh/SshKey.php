<?php

namespace App\Ssh;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** The tool's own keypair. The public half is installed on servers through the Forge API. */
class SshKey
{
    public function __construct(private readonly string $path) {}

    public static function fromConfig(): self
    {
        return new self((string) config('migrator.ssh.key_path'));
    }

    public function path(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return is_file($this->path) && is_file($this->path.'.pub');
    }

    public function publicKey(): string
    {
        if (! $this->exists()) {
            throw new RuntimeException('No SSH key yet. Run: php artisan migrator:install');
        }

        return trim((string) file_get_contents($this->path.'.pub'));
    }

    public function generate(): void
    {
        if ($this->exists()) {
            return;
        }

        File::ensureDirectoryExists(dirname($this->path), 0700);

        $result = Process::run([
            'ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', (string) config('migrator.ssh.key_name', 'forge-migrator'), '-f', $this->path,
        ]);

        if ($result->failed()) {
            throw new RuntimeException('ssh-keygen failed: '.trim($result->errorOutput()));
        }

        @chmod($this->path, 0600);
    }
}

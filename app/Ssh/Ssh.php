<?php

namespace App\Ssh;

use RuntimeException;

/** Opens connections to Forge servers with the tool's key. */
class Ssh
{
    public function __construct(private readonly SshKey $key) {}

    public function key(): SshKey
    {
        return $this->key;
    }

    /** @param  array{ip_address?: ?string, ssh_port?: ?int, name?: string}  $server  a Forge server resource */
    public function to(array $server, string $user = 'forge'): SshConnection
    {
        $host = $server['ip_address'] ?? null;

        if (blank($host)) {
            throw new RuntimeException('Server '.($server['name'] ?? '?').' has no public IP address in Forge.');
        }

        return new SshConnection(
            host: (string) $host,
            port: (int) ($server['ssh_port'] ?? 22) ?: 22,
            user: $user,
            keyPath: $this->key->path(),
            knownHostsPath: (string) config('migrator.ssh.known_hosts_path'),
            connectTimeout: (int) config('migrator.ssh.connect_timeout', 15),
            defaultTimeout: (int) config('migrator.ssh.command_timeout', 120),
        );
    }
}

<?php

namespace App\Migration;

use App\Forge\ForgeClient;
use App\Ssh\Ssh;
use App\Ssh\SshConnection;
use Illuminate\Support\Sleep;
use RuntimeException;

/** Puts the tool's public key on a server, for one unix user, through the Forge API. */
class SshKeyInstaller
{
    public function __construct(
        private readonly ForgeClient $forge,
        private readonly Ssh $ssh,
    ) {}

    /**
     * Make sure the tool can log in to $server as $user, installing its key
     * if needed, and return the working connection.
     *
     * @param  array<string, mixed>  $server  a Forge server resource
     */
    public function ensure(array $server, string $user = 'forge'): SshConnection
    {
        $connection = $this->ssh->to($server, $user);

        if ($connection->reachable()) {
            return $connection;
        }

        $serverId = (int) $server['id'];
        $name = $this->keyName($user);

        // A key of ours that no longer works (the tool's keypair was replaced) is removed first.
        foreach ($this->existing($serverId, $name, $user) as $stale) {
            $this->forge->deleteSshKey($serverId, (int) $stale['id']);
            $this->forge->waitUntil(
                fn () => $this->existing($serverId, $name, $user) === [] ?: null,
                (int) config('migrator.timeouts.resource'),
                'the old SSH key to be removed from '.$server['name'],
            );
        }

        $this->forge->createSshKey($serverId, $name, $this->ssh->key()->publicKey(), $user);

        $this->forge->waitUntil(function () use ($serverId, $name, $user) {
            $key = $this->existing($serverId, $name, $user)[0] ?? null;

            return $key && ($key['status'] ?? null) === 'installed' ? true : null;
        }, (int) config('migrator.timeouts.resource'), 'the SSH key to be installed on '.$server['name']);

        // Forge reports "installed" a moment before sshd accepts the key.
        for ($attempt = 0; $attempt < 6; $attempt++) {
            if ($connection->reachable()) {
                return $connection;
            }

            Sleep::for(5)->seconds();
        }

        throw new RuntimeException(
            "The SSH key is installed on {$server['name']} for {$user}, but the tool still cannot log in to {$connection->label()} on port {$connection->port}. Check that the server's firewall allows SSH from this host."
        );
    }

    public function keyName(string $user): string
    {
        $name = (string) config('migrator.ssh.key_name', 'forge-migrator');

        return $user === 'forge' ? $name : $name.'-'.$user;
    }

    /** @return array<int, array<string, mixed>> */
    private function existing(int $serverId, string $name, string $user): array
    {
        return array_values(array_filter(
            $this->forge->sshKeys($serverId, ['name' => $name]),
            fn (array $key) => ($key['name'] ?? null) === $name && ($key['user'] ?? 'forge') === $user,
        ));
    }
}

<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;
use App\Migration\TargetPlan;
use RuntimeException;

class CreateTargetDatabase extends Step
{
    public function label(): string
    {
        return 'Create the database and its user on the new server';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $defaults = TargetPlan::defaultDatabase((string) $c->snap('env', ''));

        // Decided once and stored before anything is created, so a retry uses the same password.
        $database = $c->state('target.db') ?? [
            'name' => $c->option('database.name') ?: $defaults['name'],
            'user' => $c->option('database.user') ?: $defaults['user'],
            'password' => TargetPlan::generatePassword(),
        ];
        $c->put('target.db', $database);
        $c->redactor->add($database['password']);

        $databaseId = $this->ensureDatabase($c, $server, $database['name']);
        $this->ensureUser($c, $server, $database, $databaseId);

        $c->targetMysql()->using(function ($mysql) use ($c) {
            $mysql->scratchTest();
            $identity = $mysql->identity();
            $c->put('target.mysql', $identity);
            $c->log("Connected as the new user and created a test table. MySQL {$identity['version']} on {$identity['hostname']}.");
        });

        $source = (string) $c->state('source.mysql.version', '');
        $target = (string) $c->state('target.mysql.version', '');

        if ($source !== '' && version_compare($target, $source, '<')) {
            $c->log("Note: the new server runs an older MySQL ({$target}) than the old one ({$source}).");
        }
    }

    private function ensureDatabase(MigrationContext $c, int $server, string $name): int
    {
        $id = $c->state('target.database_id');

        if (! $id) {
            $existing = collect($c->forge->databases($server, ['name' => $name]))->firstWhere('name', $name);

            if ($existing && ! $c->state('intent.database')) {
                throw new RuntimeException("A database named {$name} already exists on the new server and was not created by this migration.");
            }

            if (! $existing) {
                $c->put('intent.database', true);
                $existing = $c->forge->createDatabase($server, $name)
                    ?: collect($c->forge->databases($server, ['name' => $name]))->firstWhere('name', $name);
            }

            $id = (int) ($existing['id'] ?? 0);

            if (! $id) {
                throw new RuntimeException("Forge accepted the database {$name} but it cannot be found.");
            }

            $c->put('target.database_id', $id);
            $c->log("Database {$name} requested (Forge id {$id}).");
        }

        $c->wait(
            fn () => ($c->forge->database($server, (int) $id)['status'] ?? null) === 'installed' ?: null,
            'resource',
            "the database {$name} to be created",
        );

        return (int) $id;
    }

    /** @param  array{name: string, user: string, password: string}  $database */
    private function ensureUser(MigrationContext $c, int $server, array $database, int $databaseId): void
    {
        $id = $c->state('target.database_user_id');
        $name = $database['user'];

        if (! $id) {
            $existing = collect($c->forge->databaseUsers($server))->firstWhere('name', $name);

            if ($existing && ! $c->state('intent.database_user')) {
                throw new RuntimeException("A database user named {$name} already exists on the new server and was not created by this migration. Choose another user name.");
            }

            if (! $existing) {
                $c->put('intent.database_user', true);
                $existing = $c->forge->createDatabaseUser($server, $name, $database['password'], [$databaseId])
                    ?: collect($c->forge->databaseUsers($server))->firstWhere('name', $name);
            }

            $id = (int) ($existing['id'] ?? 0);

            if (! $id) {
                throw new RuntimeException("Forge accepted the database user {$name} but it cannot be found.");
            }

            $c->put('target.database_user_id', $id);
            $c->log("Database user {$name} requested (Forge id {$id}).");
        }

        $c->wait(
            fn () => ($c->forge->databaseUser($server, (int) $id)['status'] ?? null) === 'installed' ?: null,
            'resource',
            "the database user {$name} to be created",
        );
    }
}

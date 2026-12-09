<?php

namespace App\Migration;

use Illuminate\Support\Str;

/** Decides the database name, user and .env for the new site. */
class TargetPlan
{
    /** MySQL users shared by every site on a server; their password differs per server. */
    private const SHARED_USERS = ['forge', 'root'];

    /**
     * The source site's database connection, read from its .env.
     *
     * @return array{database: ?string, username: ?string, password: ?string, host: ?string, port: int}
     */
    public static function sourceDatabase(string $env): array
    {
        $editor = EnvEditor::make($env);

        return [
            'database' => $editor->get('DB_DATABASE'),
            'username' => $editor->get('DB_USERNAME'),
            'password' => $editor->get('DB_PASSWORD'),
            'host' => $editor->get('DB_HOST'),
            'port' => (int) ($editor->get('DB_PORT') ?: 3306),
        ];
    }

    /**
     * Same database name. Same user too, unless the source connects as a
     * shared user: then a dedicated one named after the database.
     *
     * @return array{name: string, user: string}
     */
    public static function defaultDatabase(string $env): array
    {
        $source = self::sourceDatabase($env);
        $name = (string) $source['database'];
        $user = (string) $source['username'];

        if ($user === '' || in_array($user, self::SHARED_USERS, true)) {
            $user = Str::limit(preg_replace('/[^A-Za-z0-9_]/', '_', $name), 32, '');
        }

        return ['name' => $name, 'user' => $user];
    }

    public static function generatePassword(): string
    {
        // Letters and digits only: safe in a .env, a MySQL option file and a shell.
        return Str::password(32, symbols: false);
    }

    /**
     * The source .env with only the database connection changed.
     *
     * @param  array{name: string, user: string, password: string}  $database
     */
    public static function rewriteEnv(string $env, array $database): string
    {
        return EnvEditor::make($env)
            ->set('DB_HOST', '127.0.0.1')
            ->set('DB_DATABASE', $database['name'])
            ->set('DB_USERNAME', $database['user'])
            ->set('DB_PASSWORD', $database['password'])
            ->toString();
    }

    /** Keys the rewrite is allowed to change; anything else differing is a bug. */
    public const REWRITTEN_KEYS = ['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'];
}

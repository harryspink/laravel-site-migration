<?php

namespace App\Console\Commands;

use App\Forge\ForgeClient;
use App\Ssh\SshKey;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('migrator:install')]
#[Description('Generate the tool\'s SSH key and check the Forge connection')]
class InstallCommand extends Command
{
    public function handle(SshKey $key, ForgeClient $forge): int
    {
        if ($key->exists()) {
            $this->components->info('SSH key already exists at '.$key->path());
        } else {
            $key->generate();
            $this->components->info('SSH key generated at '.$key->path());
        }

        $this->line('  Public key (installed on servers by the tool when needed):');
        $this->line('  '.$key->publicKey());
        $this->newLine();

        if (! $forge->isConfigured()) {
            $this->components->warn('Set FORGE_API_TOKEN and FORGE_ORGANIZATION in .env, then run this command again.');

            return self::SUCCESS;
        }

        try {
            $user = $forge->user();
            $organizations = collect($forge->organizations())->pluck('slug');
            $servers = $forge->servers();
        } catch (Throwable $e) {
            $this->components->error('Forge: '.$e->getMessage());

            if (isset($organizations) && $organizations->isNotEmpty()) {
                $this->line('  Organisations this token can see: '.$organizations->implode(', '));
            }

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Forge: signed in as %s, organisation "%s", %d server(s).',
            $user['name'] ?? $user['email'] ?? 'unknown',
            $forge->organization(),
            count($servers),
        ));

        $this->line('  Next: php artisan migrator:user   — create a login');
        $this->line('        php artisan queue:work --timeout=7200 --tries=1   — the worker that runs migrations');

        return self::SUCCESS;
    }
}

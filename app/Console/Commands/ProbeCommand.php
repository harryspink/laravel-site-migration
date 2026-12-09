<?php

namespace App\Console\Commands;

use App\Forge\ForgeClient;
use App\Migration\EnvEditor;
use App\Migration\Preflight;
use App\Migration\SnapshotBuilder;
use App\Migration\TargetPlan;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('migrator:probe
    {server? : Forge server id}
    {site? : Forge site id}
    {--target= : Also run the Forge-only preflight checks against this server id}
    {--json : Print the raw snapshot as JSON (secrets masked)}')]
#[Description('Read-only: show what the tool sees for a site on Forge. Changes nothing.')]
class ProbeCommand extends Command
{
    public function handle(ForgeClient $forge, SnapshotBuilder $builder, Preflight $preflight): int
    {
        if (! $this->argument('server')) {
            $this->table(['Id', 'Server', 'IP', 'PHP', 'Database'], collect($forge->servers())->map(fn ($server) => [
                $server['id'], $server['name'], $server['ip_address'], $server['php_version'], $server['database_type'],
            ]));
            $this->line('Run again with a server id to list its sites.');

            return self::SUCCESS;
        }

        $serverId = (int) $this->argument('server');

        if (! $this->argument('site')) {
            $this->table(['Id', 'Site', 'Type', 'PHP', 'Isolated', 'Zero-downtime'], collect($forge->sites($serverId))->map(fn ($site) => [
                $site['id'], $site['name'], $site['app_type'] ?? '', $site['php_version'] ?? '', ($site['isolated'] ?? false) ? 'yes' : 'no', ($site['zero_downtime_deployments'] ?? false) ? 'yes' : 'no',
            ]));
            $this->line('Run again with a server id and a site id.');

            return self::SUCCESS;
        }

        $snapshot = $builder->build($serverId, (int) $this->argument('site'));

        if ($this->option('json')) {
            $this->line(json_encode($this->masked($snapshot), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $site = $snapshot['site'];
        $database = TargetPlan::sourceDatabase($snapshot['env']);

        $this->components->twoColumnDetail('<options=bold>Site</>', $site['name'].' (id '.$site['id'].')');
        $this->components->twoColumnDetail('Server', $snapshot['server']['name'].' — '.$snapshot['server']['ip_address']);
        $this->components->twoColumnDetail('Type / status', ($site['app_type'] ?? '?').' / '.($site['status'] ?? '?'));
        $this->components->twoColumnDetail('PHP (as Forge reports it)', json_encode($site['php_version'] ?? null).' → '.$snapshot['paths']['php']);
        $this->components->twoColumnDetail('Unix user', $snapshot['paths']['user'].(($site['isolated'] ?? false) ? ' (isolated)' : ''));
        $this->components->twoColumnDetail('Application path', $snapshot['paths']['app']);
        $this->components->twoColumnDetail('Zero-downtime deployments', ($site['zero_downtime_deployments'] ?? false) ? 'yes' : 'no');
        $this->components->twoColumnDetail('Repository', json_encode($site['repository'] ?? null, JSON_UNESCAPED_SLASHES));
        $this->components->twoColumnDetail('Deploy key', filled($snapshot['deploy_key']) ? 'yes' : 'no');
        $this->components->twoColumnDetail('Push-to-deploy', json_encode($site['quick_deploy'] ?? null));
        $this->components->twoColumnDetail('Domains', collect($snapshot['domains'])->map(fn ($domain) => $domain['name'].' ('.$domain['type'].')')->implode(', '));
        $this->components->twoColumnDetail('Active certificates', (string) count(array_filter($snapshot['certificates'])));
        $this->components->twoColumnDetail('Database (from .env)', ($database['database'] ?? '?').' as '.($database['username'] ?? '?').' on '.($database['host'] ?? '?'));
        $this->components->twoColumnDetail('.env keys', (string) count(EnvEditor::make($snapshot['env'])->all()));
        $this->components->twoColumnDetail('Integrations on', collect($snapshot['integrations'])->filter(fn ($integration) => $integration['enabled'])->keys()->implode(', ') ?: 'none');
        $this->components->twoColumnDetail('Cron entries (besides the scheduler)', (string) count($snapshot['scheduled_jobs']));
        $this->components->twoColumnDetail('Background processes', (string) count($snapshot['background_processes']));
        $this->components->twoColumnDetail('Server-level entries mentioning the site', (string) (count($snapshot['related']['jobs']) + count($snapshot['related']['processes'])));
        $this->components->twoColumnDetail('Redirect / security rules', count($snapshot['redirect_rules']).' / '.count($snapshot['security_rules']));
        $this->components->twoColumnDetail('Webhooks / heartbeats', count($snapshot['webhooks']).' / '.count($snapshot['heartbeats']));
        $this->components->twoColumnDetail('Latest deployment', ($snapshot['latest_deployment']['status'] ?? 'none').' '.substr((string) ($snapshot['latest_deployment']['commit']['hash'] ?? ''), 0, 10));

        if ($target = $this->option('target')) {
            $this->newLine();
            $this->line('<options=bold>Preflight against server '.$target.' (Forge only, no SSH)</>');

            foreach ($preflight->api($snapshot, (int) $target, TargetPlan::defaultDatabase($snapshot['env'])) as $check) {
                $this->line(sprintf('  [%s] %s', strtoupper($check['level']), $check['title']));

                if ($check['detail'] !== '') {
                    $this->line('         '.str_replace("\n", "\n         ", $check['detail']));
                }
            }
        }

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $snapshot */
    private function masked(array $snapshot): array
    {
        $snapshot['env'] = collect(EnvEditor::make($snapshot['env'])->all())
            ->map(fn ($value) => $value === '' ? '' : '***')->all();

        foreach (['composer_credentials', 'npm_credentials'] as $key) {
            $snapshot[$key] = array_map(
                fn ($credential) => array_map(fn ($value) => is_string($value) ? '***' : $value, $credential),
                $snapshot[$key],
            );
        }

        return $snapshot;
    }
}

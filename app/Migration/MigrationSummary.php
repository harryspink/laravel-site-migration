<?php

namespace App\Migration;

use App\Ssh\SitePaths;

/** Plain-language summary of a snapshot for the review screen. */
class MigrationSummary
{
    /**
     * What is copied, split by when it happens.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array{name?: string, user?: string}  $database
     * @return array{rehearsal: array<int, array{label: string, value: string}>, final: array<int, array{label: string, value: string}>}
     */
    public static function copied(array $snapshot, array $database): array
    {
        $site = (array) ($snapshot['site'] ?? []);
        $repository = (array) ($site['repository'] ?? []);
        $source = TargetPlan::sourceDatabase((string) ($snapshot['env'] ?? ''));
        $count = fn (string $key) => count((array) ($snapshot[$key] ?? []));
        $on = fn (string $key) => (bool) ($snapshot['integrations'][$key]['enabled'] ?? false);
        $row = fn (string $label, string $value) => ['label' => $label, 'value' => $value];

        $aliases = collect($snapshot['domains'] ?? [])->reject(fn ($domain) => ($domain['type'] ?? null) === 'primary')->pluck('name');
        $certificates = count(array_filter((array) ($snapshot['certificates'] ?? [])));
        $script = trim((string) ($snapshot['deployment_script']['content'] ?? ''));

        $rehearsal = [
            $row('Site', sprintf(
                '%s — PHP %s, web directory %s',
                $site['name'] ?? '?',
                SitePaths::dotted($site['php_version'] ?? $snapshot['server']['php_version'] ?? null) ?? '?',
                isset($site['name']) ? SitePaths::for($site)->webDirectory : '/public',
            )),
            $row('Runs as', ($site['isolated'] ?? false) ? 'its own user "'.($site['user'] ?? '?').'" (isolated)' : 'the forge user'),
            $row('Deployments', ($site['zero_downtime_deployments'] ?? false) ? 'zero-downtime' : 'standard (in place)'),
            $row('Repository', trim(sprintf(
                '%s, branch %s',
                Steps\CreateTargetSite::repositoryName($repository['url'] ?? null, $repository['provider'] ?? null) ?? ($repository['url'] ?? 'none'),
                $repository['branch'] ?? '?',
            ))),
        ];

        if ($aliases->isNotEmpty()) {
            $rehearsal[] = $row('Alias domains', $aliases->implode(', '));
        }

        $rehearsal[] = $row('.env', count(EnvEditor::make((string) ($snapshot['env'] ?? ''))->all()).' keys, copied as they are except the database connection');
        $rehearsal[] = $row('Deployment script', $script === '' ? 'empty' : count(preg_split('/\R/', $script)).' lines');
        $rehearsal[] = $row('Database', sprintf(
            '%s → %s (as user %s), a trial copy',
            $source['database'] ?? '?',
            $database['name'] ?? $source['database'] ?? '?',
            $database['user'] ?? '?',
        ));

        if ($certificates > 0) {
            $rehearsal[] = $row('SSL certificates', $certificates.' cloned from the old site, so HTTPS works before DNS moves');
        }

        foreach (['redirect_rules' => 'Redirect rules', 'composer_credentials' => 'Composer credentials', 'npm_credentials' => 'npm credentials'] as $key => $label) {
            if ($count($key) > 0) {
                $rehearsal[] = $row($label, (string) $count($key));
            }
        }

        foreach (['octane' => 'Octane', 'reverb' => 'Reverb', 'inertia' => 'Inertia SSR'] as $key => $label) {
            if ($on($key)) {
                $rehearsal[] = $row($label, 'enabled, because it serves requests');
            }
        }

        $final = [$row('Database', 'a fresh copy, taken while the old site is down')];

        foreach (['scheduler' => 'Scheduler', 'horizon' => 'Horizon', 'pulse' => 'Pulse'] as $key => $label) {
            if ($on($key)) {
                $final[] = $row($label, 'switched on');
            }
        }

        foreach (['scheduled_jobs' => 'Cron entries', 'background_processes' => 'Background processes', 'webhooks' => 'Deployment webhooks', 'heartbeats' => 'Heartbeats'] as $key => $label) {
            if ($count($key) > 0) {
                $final[] = $row($label, (string) $count($key));
            }
        }

        if ($site['quick_deploy'] ?? false) {
            $final[] = $row('Push to deploy', 'switched on');
        }

        return ['rehearsal' => $rehearsal, 'final' => $final];
    }

    /**
     * The .env lines that will differ on the new site. The password is never shown.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array{name?: string, user?: string}  $database
     * @return array<int, array{key: string, from: string, to: string}>
     */
    public static function envChanges(array $snapshot, array $database): array
    {
        $env = EnvEditor::make((string) ($snapshot['env'] ?? ''));

        $changes = [
            ['key' => 'DB_HOST', 'from' => (string) $env->get('DB_HOST'), 'to' => '127.0.0.1'],
            ['key' => 'DB_DATABASE', 'from' => (string) $env->get('DB_DATABASE'), 'to' => (string) ($database['name'] ?? '')],
            ['key' => 'DB_USERNAME', 'from' => (string) $env->get('DB_USERNAME'), 'to' => (string) ($database['user'] ?? '')],
        ];

        $changes = array_values(array_filter($changes, fn (array $change) => $change['from'] !== $change['to']));

        $changes[] = ['key' => 'DB_PASSWORD', 'from' => '(old password)', 'to' => '(new password, generated for the new server)'];

        return $changes;
    }
}

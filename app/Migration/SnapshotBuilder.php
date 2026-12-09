<?php

namespace App\Migration;

use App\Forge\ForgeClient;
use App\Ssh\SitePaths;

/**
 * Reads everything Forge knows about a site into one array: the source of
 * truth for what gets recreated on the target. Read-only.
 */
class SnapshotBuilder
{
    public const INTEGRATIONS = [
        'scheduler' => 'laravel-scheduler',
        'horizon' => 'horizon',
        'octane' => 'octane',
        'reverb' => 'reverb',
        'pulse' => 'pulse',
        'inertia' => 'inertia',
        'maintenance' => 'laravel-maintenance',
    ];

    public function __construct(private readonly ForgeClient $forge) {}

    /** @return array<string, mixed> */
    public function build(int $serverId, int $siteId): array
    {
        $server = $this->forge->server($serverId);
        $site = $this->forge->site($siteId);

        $phpVersions = collect($this->forge->phpVersions($serverId))
            ->map(fn (array $version) => SitePaths::dotted($version['version'] ?? null))
            ->filter()->values()->all();

        $paths = SitePaths::for($site, $server['php_version'] ?? null);

        $domains = $this->forge->domains($serverId, $siteId);

        $certificates = [];
        foreach ($domains as $domain) {
            $certificates[$domain['id']] = $this->forge->activeCertificate($serverId, $siteId, $domain['id']);
        }

        $integrations = [];
        foreach (self::INTEGRATIONS as $key => $name) {
            $integrations[$key] = $this->forge->integration($serverId, $siteId, $name);
        }

        // Processes and cron entries owned by an integration come back when the
        // integration is enabled on the target; copying them too would double them.
        $integrationProcesses = collect($integrations)->pluck('process_id')->filter()->all();
        $schedulerJob = $integrations['scheduler']['job_id'] ?? null;

        // With the scheduler integration off, a `schedule:run` entry is the site's scheduler
        // made by hand. Nothing else would bring it to the new site, so it stays in the list
        // and is copied like any other cron entry.
        $schedulerOn = (bool) ($integrations['scheduler']['enabled'] ?? false);

        $siteJobs = collect($this->forge->siteScheduledJobs($serverId, $siteId))
            ->reject(fn (array $job) => $job['id'] === $schedulerJob)
            ->reject(fn (array $job) => $schedulerOn && self::isSchedulerCommand($job['command'] ?? ''))
            ->values()->all();

        $siteProcesses = collect($this->forge->backgroundProcesses($serverId, $siteId))
            ->reject(fn (array $process) => in_array($process['id'], $integrationProcesses, true))
            ->values()->all();

        $siteJobIds = [...array_column($siteJobs, 'id'), $schedulerJob];
        $siteProcessIds = [...array_column($siteProcesses, 'id'), ...$integrationProcesses];

        $relatedJobs = collect($this->forge->serverScheduledJobs($serverId))
            ->reject(fn (array $job) => in_array($job['id'], $siteJobIds, true))
            ->filter(fn (array $job) => str_contains($job['command'] ?? '', $paths->root))
            ->values()->all();

        $relatedProcesses = collect($this->forge->backgroundProcesses($serverId))
            ->reject(fn (array $process) => in_array($process['id'], $siteProcessIds, true))
            ->filter(fn (array $process) => str_contains(($process['command'] ?? '').' '.($process['directory'] ?? ''), $paths->root))
            ->values()->all();

        return [
            'taken_at' => now()->toIso8601String(),
            'server' => $server,
            'php_versions' => $phpVersions,
            'site' => $site,
            'paths' => ['user' => $paths->user, 'root' => $paths->root, 'app' => $paths->app, 'php' => $paths->php],
            'domains' => $domains,
            'certificates' => $certificates,
            'env' => $this->forge->environment($serverId, $siteId),
            'deployment_script' => $this->forge->deploymentScript($serverId, $siteId),
            'integrations' => $integrations,
            'scheduled_jobs' => $siteJobs,
            'background_processes' => $siteProcesses,
            'related' => ['jobs' => $relatedJobs, 'processes' => $relatedProcesses],
            'redirect_rules' => $this->forge->siteList($serverId, $siteId, 'redirect-rules'),
            'security_rules' => $this->forge->siteList($serverId, $siteId, 'security-rules'),
            'webhooks' => $this->forge->siteList($serverId, $siteId, 'webhooks'),
            'heartbeats' => $this->forge->siteList($serverId, $siteId, 'heartbeats'),
            'composer_credentials' => $this->forge->siteList($serverId, $siteId, 'composer/credentials'),
            'npm_credentials' => $this->forge->siteList($serverId, $siteId, 'npm/credentials'),
            'healthcheck' => $this->forge->healthcheck($serverId, $siteId),
            'deploy_key' => $this->forge->deployKey($serverId, $siteId),
            'latest_deployment' => $this->forge->deployments($serverId, $siteId, 1)[0] ?? null,
            'nginx' => $this->forge->nginx($serverId, $siteId),
        ];
    }

    public static function isSchedulerCommand(string $command): bool
    {
        return (bool) preg_match('/artisan\s+schedule:run\b/', $command);
    }
}

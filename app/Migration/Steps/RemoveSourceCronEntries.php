<?php

namespace App\Migration\Steps;

use App\Migration\ForgeOps;
use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\Step;

/**
 * Cron entries that call artisan directly keep firing in maintenance mode
 * (only tasks inside `schedule:run` are held back). Left in place they
 * would run on both servers once the new one goes live. Forge has no
 * "pause", so they are removed here and recreated by abort or rollback.
 */
class RemoveSourceCronEntries extends Step
{
    public function label(): string
    {
        return 'Remove the old site\'s own cron entries';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->snap('scheduled_jobs', []) === [] && $c->state('window.removed_jobs', []) === []
            ? 'the old site has no cron entries besides the Laravel scheduler, which maintenance mode holds back.'
            : null;
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->sourceServerId();
        $site = $c->sourceSiteId();

        $present = collect($c->forge->siteScheduledJobs($server, $site))->keyBy('id');

        foreach ($c->snap('scheduled_jobs', []) as $job) {
            if (! $present->has($job['id'])) {
                continue;
            }

            // The definition is recorded before the entry is deleted.
            $removed = collect((array) $c->state('window.removed_jobs', []))
                ->reject(fn (array $recorded) => $recorded['command'] === $job['command'] && $recorded['user'] === $job['user'])
                ->push(self::definition($job))
                ->values()->all();
            $c->put('window.removed_jobs', $removed);

            ForgeOps::deleteSiteJob($c, $server, $site, (int) $job['id']);
            $c->log("Removed: {$job['command']}");
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    public static function definition(array $job): array
    {
        $frequency = strtolower((string) ($job['frequency'] ?? 'custom'));
        $known = ['minutely', 'hourly', 'nightly', 'weekly', 'monthly', 'reboot', 'custom'];

        return array_filter([
            'name' => $job['name'] ?? null,
            'command' => $job['command'],
            'user' => $job['user'] ?? 'forge',
            'frequency' => in_array($frequency, $known, true) ? $frequency : 'custom',
            'cron' => in_array($frequency, $known, true) && $frequency !== 'custom' ? null : ($job['cron'] ?? null),
        ], fn ($value) => $value !== null);
    }
}

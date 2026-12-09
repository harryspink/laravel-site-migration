<?php

namespace App\Migration\Steps;

use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\Step;

class CreateTargetCronEntries extends Step
{
    public function label(): string
    {
        return 'Go live: create the site\'s cron entries on the new server';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->snap('scheduled_jobs', []) === [] ? 'the old site has no cron entries besides the Laravel scheduler.' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        $existing = collect($c->forge->siteScheduledJobs($server, $site));

        foreach ($c->snap('scheduled_jobs', []) as $job) {
            if ($existing->contains(fn (array $current) => $current['command'] === $job['command'] && $current['user'] === $job['user'])) {
                $c->log("Already present: {$job['command']}");

                continue;
            }

            $c->forge->createSiteScheduledJob($server, $site, RemoveSourceCronEntries::definition($job));
            $c->log("Created: {$job['command']}");
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Enums\MigrationStatus;
use App\Forge\ForgeClient;
use App\Jobs\Heartbeat;
use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationRunner;
use App\Migration\SiteProbe;
use App\Models\SiteMigration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

#[Signature('migrator:watch')]
#[Description('Check that cut-over sites\' old copies are still down, and fail runs whose worker died')]
class WatchCommand extends Command
{
    public function handle(ForgeClient $forge, SiteProbe $probe, MigrationRunner $runner): int
    {
        // Shown on the System page, so a stopped scheduler or queue worker is noticed.
        Cache::put('migrator:scheduler-seen', now()->toIso8601String(), now()->addWeek());
        Heartbeat::dispatch();

        if ($stale = $runner->failStale()) {
            $this->components->warn("{$stale} run(s) had no heartbeat and were marked failed.");
        }

        // After cutover the old site is still installed. If it comes back up, two
        // copies of the site are live at once; someone needs to know quickly.
        SiteMigration::where('status', MigrationStatus::CutOver)->each(function (SiteMigration $migration) use ($forge, $probe) {
            try {
                $problem = SourceIsDown::problemFor($forge, $probe, $migration);
            } catch (Throwable $e) {
                $problem = 'The old site could not be checked: '.$e->getMessage();
            }

            $migration->update(['source_alert' => $problem, 'source_checked_at' => now()]);

            $problem
                ? $this->components->error("{$migration->domain}: {$problem}")
                : $this->components->info("{$migration->domain}: the old site is still down.");
        });

        return self::SUCCESS;
    }
}

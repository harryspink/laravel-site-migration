<?php

namespace App\Migration\Steps;

use App\Migration\Guards\ServersDiffer;
use App\Migration\Guards\TargetNotLive;
use App\Migration\Guards\TargetQuiet;
use App\Migration\MigrationContext;
use App\Migration\Step;
use App\Ssh\DatabaseCopier;
use RuntimeException;

/**
 * Replaces the new site's database with a fresh copy of the old one.
 *
 * This is the one destructive operation on the target, so it is fenced:
 * the new site must not be live, must not be serving requests, and its
 * MySQL must be provably a different machine from the old site's.
 */
abstract class ImportDatabase extends Step
{
    public function __construct(private readonly DatabaseCopier $copier) {}

    /** At cutover the copy must be exact; in rehearsal the old site is live and still changing. */
    abstract protected function exact(): bool;

    public function guards(): array
    {
        return [TargetNotLive::class, ServersDiffer::class, TargetQuiet::class];
    }

    public function handle(MigrationContext $c): void
    {
        $timeout = (int) config('migrator.timeouts.database_copy');
        $source = $c->sourceMysql();
        $target = $c->targetMysql();

        $source->open();
        $target->open();

        try {
            $c->log("Emptying {$target->database()} on the new server.");
            $target->emptySchema();

            $c->log("Copying {$source->database()} from the old server.");
            $started = microtime(true);
            $this->copier->copy($source, $target, $timeout);
            $seconds = round(microtime(true) - $started, 1);
            $c->log("Copy finished in {$seconds}s. Comparing both sides.");

            $sourcePrint = $source->fingerprint($timeout);
            $targetPrint = $target->fingerprint($timeout);

            $this->compare($c, $sourcePrint, $targetPrint);
            $this->compareObjects($c, $source->objects(), $target->objects());

            $c->put('target.import', [
                'at' => now()->toIso8601String(),
                'seconds' => $seconds,
                'tables' => count($targetPrint),
                'rows' => array_sum(array_column($targetPrint, 'rows')),
            ]);

            $c->log(sprintf('%d tables, %s rows on the new server.', count($targetPrint), number_format(array_sum(array_column($targetPrint, 'rows')))));
        } finally {
            $source->close();
            $target->close();
        }
    }

    /**
     * @param  array<string, array{rows: int, checksum: string}>  $source
     * @param  array<string, array{rows: int, checksum: string}>  $target
     */
    private function compare(MigrationContext $c, array $source, array $target): void
    {
        if (! $this->exact()) {
            $differences = DatabaseCopier::differences($source, $target, compareChecksums: false);

            if (array_diff(array_keys($source), array_keys($target)) !== []) {
                throw new RuntimeException('Tables are missing on the new server after the copy: '.implode('; ', $differences));
            }

            if ($differences !== []) {
                $c->log('Row counts differ for '.count($differences).' table(s). That is expected here: the old site is live and kept writing during the copy.');
            }

            return;
        }

        // Did the old database stay still while it was copied?
        $drift = DatabaseCopier::differences((array) $c->state('window.fingerprint', []), $source);

        if ($drift !== []) {
            throw new RuntimeException(
                'The old database changed while it was being copied, so something is still writing to it: '
                .implode('; ', array_slice($drift, 0, 8)).'. Find what is writing (a worker, a cron entry, or a MySQL scheduled event), then retry this step.'
            );
        }

        // Checksums are only comparable between identical MySQL versions.
        $sameVersion = self::series((string) $c->state('source.mysql.version')) === self::series((string) $c->state('target.mysql.version'));
        $differences = DatabaseCopier::differences($source, $target, compareChecksums: $sameVersion);

        if ($differences !== []) {
            throw new RuntimeException('The copy does not match the old database: '.implode('; ', array_slice($differences, 0, 8)));
        }

        $c->log($sameVersion
            ? 'Row counts and checksums match on every table.'
            : 'Row counts match on every table (checksums are not comparable between different MySQL versions).');
    }

    /**
     * Views, triggers, routines and events hold no rows, so the comparison
     * above cannot miss them: count them on both sides.
     *
     * @param  array<string, int>  $source
     * @param  array<string, int>  $target
     */
    private function compareObjects(MigrationContext $c, array $source, array $target): void
    {
        $missing = [];

        foreach ($source as $kind => $count) {
            if (($target[$kind] ?? 0) !== $count) {
                $missing[] = "{$kind}: {$count} on the old server, ".($target[$kind] ?? 0).' on the new one';
            }
        }

        if ($missing !== []) {
            throw new RuntimeException('The copy does not have the same views, triggers, routines and events as the old database ('.implode('; ', $missing).').');
        }

        if (array_sum($source) > 0) {
            $c->log(sprintf('Also copied: %d view(s), %d trigger(s), %d routine(s), %d scheduled event(s).', $source['views'], $source['triggers'], $source['routines'], $source['events']));
        }
    }

    private static function series(string $version): string
    {
        return preg_match('/^(\d+\.\d+)/', $version, $m) ? $m[1] : $version;
    }
}

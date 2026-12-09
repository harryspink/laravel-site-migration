<?php

namespace App\Ssh;

use App\Support\KeepAlive;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Streams a database from one server into another:
 *
 *   ssh source "mysqldump … | gzip"  |  ssh target "gunzip | mysql …"
 *
 * The data passes through this host as a stream; nothing is written to disk.
 */
class DatabaseCopier
{
    /**
     * Both sides must be open(). Every stage runs under `pipefail`, so a dump
     * that dies half-way fails the copy instead of importing a truncated file.
     */
    public function copy(RemoteMysql $source, RemoteMysql $target, int $timeout): void
    {
        $dump = $source->connection()->shellCommand(
            'bash -o pipefail -c '.escapeshellarg($source->dumpCommand())
        );

        $import = $target->connection()->shellCommand(
            'bash -o pipefail -c '.escapeshellarg($target->importCommand())
        );

        try {
            $result = KeepAlive::run(Process::timeout($timeout), ['bash', '-o', 'pipefail', '-c', $dump.' | '.$import]);
        } catch (ProcessTimedOutException) {
            throw new RuntimeException("The database copy did not finish within {$timeout}s.");
        }

        if ($result->failed()) {
            $error = trim($result->errorOutput()) ?: trim($result->output()) ?: 'no output';

            throw new RuntimeException(sprintf('The database copy failed (exit %d): %s', $result->exitCode(), $error).self::advice($error));
        }
    }

    /** What to do about an import error whose fix is not obvious from MySQL's own message. */
    private static function advice(string $error): string
    {
        if (str_contains($error, 'ERROR 1419')) {
            return "\n\nThe old database has triggers or stored functions. MySQL on the new server has binary logging switched on, and then only an administrator may create those."
                .' Sign in to MySQL on the new server as an administrator (the "forge" database user) and run:'
                ."\n\n    SET PERSIST log_bin_trust_function_creators = 1;\n\nThen retry this step.";
        }

        return '';
    }

    /**
     * Compare two fingerprints and describe every difference.
     *
     * @param  array<string, array{rows: int, checksum: string}>  $a
     * @param  array<string, array{rows: int, checksum: string}>  $b
     * @return array<int, string>
     */
    public static function differences(array $a, array $b, bool $compareChecksums = true): array
    {
        $differences = [];

        foreach (array_diff(array_keys($a), array_keys($b)) as $table) {
            $differences[] = "{$table}: missing on the second side";
        }

        foreach (array_diff(array_keys($b), array_keys($a)) as $table) {
            $differences[] = "{$table}: only on the second side";
        }

        foreach (array_intersect(array_keys($a), array_keys($b)) as $table) {
            if ($a[$table]['rows'] !== $b[$table]['rows']) {
                $differences[] = "{$table}: {$a[$table]['rows']} rows vs {$b[$table]['rows']}";
            } elseif ($compareChecksums && $a[$table]['checksum'] !== $b[$table]['checksum']) {
                $differences[] = "{$table}: same row count, different checksum";
            }
        }

        return $differences;
    }
}

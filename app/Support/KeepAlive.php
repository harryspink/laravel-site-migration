<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;

/**
 * Lets long-running work show that it is still alive.
 *
 * A database copy can block for many minutes without logging anything. The
 * runner registers a callback that records a heartbeat for the run; anything
 * that waits on a process calls tick() while it waits, so a busy worker is
 * never mistaken for a dead one.
 */
final class KeepAlive
{
    private const INTERVAL = 5.0;

    private static ?Closure $beat = null;

    private static float $last = 0.0;

    public static function using(?Closure $beat): void
    {
        self::$beat = $beat;
        self::$last = 0.0;
    }

    public static function tick(): void
    {
        if (! self::$beat) {
            return;
        }

        $now = microtime(true);

        if ($now - self::$last < self::INTERVAL) {
            return;
        }

        self::$last = $now;
        (self::$beat)();
    }

    /**
     * Run a process to the end, ticking while it works. Behaves like
     * $pending->run(): the configured timeout still applies.
     *
     * @param  array<int, string>|string  $command
     */
    public static function run(PendingProcess $pending, array|string $command): ProcessResult
    {
        $process = $pending->start($command);

        while ($process->running()) {
            $process->ensureNotTimedOut();
            self::tick();
            usleep(20_000);
        }

        return $process->wait();
    }
}

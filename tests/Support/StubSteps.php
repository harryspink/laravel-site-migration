<?php

namespace Tests\Support;

use App\Migration\GuardFailed;
use App\Migration\Guards\Guard;
use App\Migration\MigrationContext;
use App\Migration\MigrationRunner;
use App\Migration\NeedsAttention;
use App\Migration\Step;
use App\Support\KeepAlive;
use RuntimeException;

/** Shared record of what the stub steps did, reset by each test. */
class StepLog
{
    /** @var array<int, string> */
    public static array $ran = [];

    public static int $failures = 0;

    public static bool $guardHolds = true;

    public static function reset(): void
    {
        self::$ran = [];
        self::$failures = 0;
        self::$guardHolds = true;
    }
}

class StepA extends Step
{
    public function label(): string
    {
        return 'Step A';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'A';
        $c->log('A ran');
    }
}

class StepB extends StepA
{
    public function label(): string
    {
        return 'Step B';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'B';
    }
}

/** Fails as many times as StepLog::$failures says, then succeeds. */
class FlakyStep extends Step
{
    public function label(): string
    {
        return 'Flaky step';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'flaky';

        if (StepLog::$failures > 0) {
            StepLog::$failures--;

            throw new RuntimeException('Forge said no, password was '.Fixtures::DB_PASSWORD);
        }
    }
}

class AskingStep extends Step
{
    public function label(): string
    {
        return 'Asking step';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'asking';

        if (! $c->acknowledged()) {
            throw new NeedsAttention('Are you sure?', acknowledgeable: true);
        }
    }
}

class WaitingStep extends Step
{
    public function label(): string
    {
        return 'Waiting step';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'waiting';

        if (StepLog::$failures > 0) {
            StepLog::$failures--;

            throw new NeedsAttention('Do something outside the tool first.');
        }
    }
}

class SkippedStep extends Step
{
    public function label(): string
    {
        return 'Skipped step';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return 'nothing to do.';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'skipped';
    }
}

class StubGuard implements Guard
{
    public function check(MigrationContext $c): void
    {
        if (! StepLog::$guardHolds) {
            throw new GuardFailed('The safety condition does not hold.');
        }
    }
}

class GuardedStep extends Step
{
    public function label(): string
    {
        return 'Guarded step';
    }

    public function guards(): array
    {
        return [StubGuard::class];
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'guarded';
    }
}

class SecretLoggingStep extends Step
{
    public function label(): string
    {
        return 'Secret logging step';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'secret';
        $c->log('connecting with '.Fixtures::DB_PASSWORD.' and '.Fixtures::STRIPE_SECRET.' and new-target-password');
    }
}

/** Presses "Stop" from inside a step, as a person would while it is working. */
class StoppingStep extends Step
{
    public function label(): string
    {
        return 'Stopping step';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'stopping';
        app(MigrationRunner::class)->stop($c->run);
    }
}

/** Presses "Stop" and then "Retry" while the step is still working. */
class StopAndContinueStep extends Step
{
    public function label(): string
    {
        return 'Stop-and-continue step';
    }

    public function handle(MigrationContext $c): void
    {
        StepLog::$ran[] = 'stop-continue';
        app(MigrationRunner::class)->stop($c->run);
        app(MigrationRunner::class)->resume($c->run->fresh());
    }
}

/** Stands in for a long command: nothing is logged, only the keep-alive ticks. */
class SlowStep extends Step
{
    public static bool $beatDuringStep = false;

    public function label(): string
    {
        return 'Slow step';
    }

    public function handle(MigrationContext $c): void
    {
        $c->run->forceFill(['heartbeat_at' => now()->subMinutes(20)])->saveQuietly();

        KeepAlive::tick();

        self::$beatDuringStep = $c->run->fresh()->heartbeat_at->gt(now()->subMinute());
    }
}

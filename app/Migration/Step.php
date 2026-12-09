<?php

namespace App\Migration;

/**
 * One unit of a migration run.
 *
 * Steps must be safe to run twice: a run that failed is resumed at the
 * failed step, so handle() first looks for work it already did (ids it
 * recorded in the migration's state, or a matching resource on Forge)
 * before creating anything.
 */
abstract class Step
{
    abstract public function label(): string;

    /**
     * Conditions that must hold every time this step runs, including retries.
     *
     * @return array<int, class-string<Guards\Guard>>
     */
    public function guards(): array
    {
        return [];
    }

    /** A reason to skip this step for this migration, or null to run it. */
    public function skipReason(MigrationContext $c): ?string
    {
        return null;
    }

    abstract public function handle(MigrationContext $c): void;
}

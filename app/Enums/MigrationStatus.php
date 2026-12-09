<?php

namespace App\Enums;

enum MigrationStatus: string
{
    case Draft = 'draft';
    case Rehearsing = 'rehearsing';
    case Rehearsed = 'rehearsed';
    case Finalizing = 'finalizing';
    case CutOver = 'cut_over';
    case RolledBack = 'rolled_back';
    case Completed = 'completed';
    case Discarded = 'discarded';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Not started',
            self::Rehearsing => 'Rehearsal',
            self::Rehearsed => 'Rehearsed',
            self::Finalizing => 'Final cutover',
            self::CutOver => 'Cut over — awaiting DNS',
            self::RolledBack => 'Rolled back',
            self::Completed => 'Completed',
            self::Discarded => 'Discarded',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft, self::Discarded => 'zinc',
            self::Rehearsing, self::Finalizing => 'amber',
            self::Rehearsed => 'sky',
            self::CutOver => 'violet',
            self::RolledBack => 'orange',
            self::Completed => 'green',
        };
    }

    /** The target has taken over from the source; its data must never be replaced again. */
    public function isLive(): bool
    {
        return in_array($this, [self::CutOver, self::Completed], true);
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::Completed, self::Discarded], true);
    }
}

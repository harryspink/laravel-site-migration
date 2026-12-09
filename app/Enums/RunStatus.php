<?php

namespace App\Enums;

enum RunStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Waiting = 'waiting';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return in_array($this, [self::Pending, self::Running], true);
    }

    /** Still open: it can be continued or retried, and blocks other runs. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Running, self::Waiting, self::Failed], true);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'zinc',
            self::Running => 'amber',
            self::Waiting => 'sky',
            self::Succeeded => 'green',
            self::Failed => 'red',
            self::Cancelled => 'zinc',
        };
    }
}

<?php

namespace App\Enums;

enum StepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Waiting = 'waiting';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function isSettled(): bool
    {
        return in_array($this, [self::Done, self::Skipped], true);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'zinc',
            self::Running => 'amber',
            self::Waiting => 'sky',
            self::Done => 'green',
            self::Failed => 'red',
            self::Skipped => 'zinc',
        };
    }
}

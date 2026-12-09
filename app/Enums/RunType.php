<?php

namespace App\Enums;

enum RunType: string
{
    case Rehearsal = 'rehearsal';
    case Final = 'final';
    case Abort = 'abort';
    case Rollback = 'rollback';
    case Certificates = 'certificates';
    case Complete = 'complete';
    case Discard = 'discard';

    public function label(): string
    {
        return match ($this) {
            self::Rehearsal => 'Rehearsal',
            self::Final => 'Final cutover',
            self::Abort => 'Abort cutover',
            self::Rollback => 'Roll back',
            self::Certificates => 'Issue certificates',
            self::Complete => 'Mark complete',
            self::Discard => 'Discard',
        };
    }
}

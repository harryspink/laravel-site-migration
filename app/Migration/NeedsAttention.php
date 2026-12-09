<?php

namespace App\Migration;

use RuntimeException;

/**
 * Thrown by a step that cannot go on without a person: the run pauses in
 * "waiting" and the page shows the message with a Continue button.
 *
 * When $acknowledgeable is true, pressing Continue records an
 * acknowledgement and the step proceeds past the check that raised this.
 * Otherwise Continue simply runs the step again (the person is expected
 * to have fixed something outside the tool first).
 */
class NeedsAttention extends RuntimeException
{
    public function __construct(string $message, public readonly bool $acknowledgeable = false)
    {
        parent::__construct($message);
    }
}

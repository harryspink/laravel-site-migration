<?php

namespace Tests\Support;

use RuntimeException;

/** Thrown inside FakeForge to answer a request with an error status straight away. */
class FakeForgeAbort extends RuntimeException
{
    /** @param  array<string|int, mixed>  $body */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct('FakeForge answered '.$status);
    }
}

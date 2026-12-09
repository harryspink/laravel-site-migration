<?php

namespace App\Ssh;

use RuntimeException;

class SshException extends RuntimeException
{
    public function __construct(string $message, public readonly ?SshResult $result = null)
    {
        parent::__construct($message);
    }
}

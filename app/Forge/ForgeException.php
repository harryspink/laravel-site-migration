<?php

namespace App\Forge;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

class ForgeException extends RuntimeException
{
    /** @param  array<string, array<int, string>>  $errors */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly array $errors = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function fromResponse(string $method, string $path, Response $response): self
    {
        $message = $response->json('message') ?: 'HTTP '.$response->status();
        $errors = $response->json('errors') ?? [];

        $detail = collect($errors)->flatten()->implode(' ');

        return new self(
            trim("Forge {$method} {$path} failed ({$response->status()}): {$message} {$detail}"),
            $response->status(),
            is_array($errors) ? $errors : [],
        );
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    public function isValidation(): bool
    {
        return $this->status === 422;
    }
}

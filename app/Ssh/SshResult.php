<?php

namespace App\Ssh;

class SshResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output,
        public readonly string $errorOutput,
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }

    public function trimmed(): string
    {
        return trim($this->output);
    }

    /** @return array<int, string> */
    public function lines(): array
    {
        return $this->trimmed() === '' ? [] : preg_split('/\R/', $this->trimmed());
    }

    /** Decode JSON printed after a marker, ignoring any noise around it. */
    public function jsonAfter(string $marker): ?array
    {
        $position = strrpos($this->output, $marker);

        if ($position === false) {
            return null;
        }

        $line = strtok(substr($this->output, $position + strlen($marker)), "\n");
        $decoded = json_decode((string) $line, true);

        return is_array($decoded) ? $decoded : null;
    }
}

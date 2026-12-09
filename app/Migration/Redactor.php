<?php

namespace App\Migration;

/** Masks known secrets before anything is written to a step log or error. */
class Redactor
{
    /** @var array<string, true> */
    private array $secrets = [];

    public function add(?string ...$secrets): self
    {
        foreach ($secrets as $secret) {
            // Short values would mask ordinary words; they are not secrets worth hiding.
            if (is_string($secret) && strlen($secret) >= 6) {
                $this->secrets[$secret] = true;
            }
        }

        return $this;
    }

    /** Treat every credential-looking value in a .env file as a secret. */
    public function addFromEnv(?string $env): self
    {
        if (blank($env)) {
            return $this;
        }

        foreach (EnvEditor::make($env)->all() as $key => $value) {
            if (preg_match('/(PASSWORD|SECRET|TOKEN|_KEY|PRIVATE|CREDENTIAL|DSN|_URL)$/i', $key) && $key !== 'APP_URL') {
                $this->add($value);
            }
        }

        return $this;
    }

    public function redact(string $text): string
    {
        if ($this->secrets === []) {
            return $text;
        }

        return str_replace(array_keys($this->secrets), '********', $text);
    }
}

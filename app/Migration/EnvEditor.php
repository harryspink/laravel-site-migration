<?php

namespace App\Migration;

/**
 * Reads and rewrites values in a .env file without disturbing the rest of
 * it: comments, blank lines, ordering and other keys' quoting stay as they
 * are. Only the lines for keys passed to set() change.
 */
class EnvEditor
{
    /** @var array<int, array{raw: string, key: ?string, value: ?string}> */
    private array $entries = [];

    public function __construct(string $content)
    {
        $this->parse($content);
    }

    public static function make(string $content): self
    {
        return new self($content);
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /** The value in effect: when a key is defined twice, the last one wins. */
    public function get(string $key): ?string
    {
        $value = null;

        foreach ($this->entries as $entry) {
            if ($entry['key'] === $key) {
                $value = $entry['value'];
            }
        }

        return $value;
    }

    /** @return array<string, string> */
    public function all(): array
    {
        $values = [];

        foreach ($this->entries as $entry) {
            if ($entry['key'] !== null) {
                $values[$entry['key']] = (string) $entry['value'];
            }
        }

        return $values;
    }

    /** Set a key everywhere it is defined, or append it if it is not. */
    public function set(string $key, string $value): self
    {
        $line = $key.'='.self::encode($value);
        $found = false;

        foreach ($this->entries as $index => $entry) {
            if ($entry['key'] === $key) {
                $this->entries[$index] = ['raw' => $line, 'key' => $key, 'value' => $value];
                $found = true;
            }
        }

        if (! $found) {
            $this->entries[] = ['raw' => $line, 'key' => $key, 'value' => $value];
        }

        return $this;
    }

    public function toString(): string
    {
        return implode("\n", array_column($this->entries, 'raw'))."\n";
    }

    /**
     * Keys whose value differs between two files (added, removed or changed).
     *
     * @return array<int, string>
     */
    public static function changedKeys(string $before, string $after): array
    {
        $a = self::make($before)->all();
        $b = self::make($after)->all();

        $changed = [];

        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $key) {
            if (($a[$key] ?? null) !== ($b[$key] ?? null)) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    private function parse(string $content): void
    {
        $lines = preg_split('/\r\n|\n|\r/', rtrim($content, "\r\n"));

        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $raw = $lines[$i];

            if (! preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=(.*)$/s', $raw, $m)) {
                $this->entries[] = ['raw' => $raw, 'key' => null, 'value' => null];

                continue;
            }

            $rest = ltrim($m[2]);

            // A double-quoted value may run over several lines (private keys, JSON).
            if (str_starts_with($rest, '"')) {
                while (! self::closesDoubleQuote($rest) && $i + 1 < $count) {
                    $i++;
                    $raw .= "\n".$lines[$i];
                    $rest .= "\n".$lines[$i];
                }
            }

            $this->entries[] = ['raw' => $raw, 'key' => $m[1], 'value' => self::decode($rest)];
        }
    }

    private static function closesDoubleQuote(string $value): bool
    {
        return (bool) preg_match('/^"(?:[^"\\\\]|\\\\.)*"/s', $value);
    }

    private static function decode(string $value): string
    {
        if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/s', $value, $m)) {
            return strtr($m[1], ['\\"' => '"', '\\\\' => '\\', '\\n' => "\n", '\\$' => '$']);
        }

        if (preg_match("/^'([^']*)'/", $value, $m)) {
            return $m[1];
        }

        // Unquoted: an inline comment starts at whitespace followed by "#".
        return trim((string) preg_replace('/\s+#.*$/', '', $value));
    }

    private static function encode(string $value): string
    {
        if ($value !== '' && preg_match('/^[A-Za-z0-9_.:\/@+\-]+$/', $value)) {
            return $value;
        }

        return '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\n" => '\\n']).'"';
    }
}

<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;
use App\Support\KeepAlive;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** Copies files chosen in the wizard that are not in git (for example Passport keys). */
class CopyExtraFiles extends Step
{
    public function label(): string
    {
        return 'Copy the selected files that are not in git';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $this->files($c) === [] ? 'no files were selected.' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $files = $this->files($c);

        $source = $c->sourceApp();
        $target = $c->targetApp();

        $pack = $source->connection()->shellCommand(self::packCommand($source->paths()->app, $files));
        $unpack = $target->connection()->shellCommand(self::unpackCommand($target->paths()->app, $files));

        try {
            $result = KeepAlive::run(Process::timeout(600), ['bash', '-o', 'pipefail', '-c', $pack.' | '.$unpack]);
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('Copying files did not finish within 600s.');
        }

        if ($result->failed()) {
            throw new RuntimeException('Copying files failed: '.(trim($result->errorOutput()) ?: trim($result->output())));
        }

        $c->log('Copied: '.implode(', ', $files).'.');
    }

    /**
     * @param  array<int, string>  $files  paths relative to the application directory
     */
    public static function packCommand(string $app, array $files): string
    {
        return 'cd '.escapeshellarg($app).' && tar -czf - -- '.implode(' ', array_map('escapeshellarg', $files));
    }

    /**
     * Unpack into a private temporary directory, then put each file in place by path.
     *
     * On a zero-downtime site storage/ is a symlink out of the release
     * directory. tar refuses to write through such a link (and would
     * replace it without --keep-directory-symlink); cp simply follows it.
     *
     * @param  array<int, string>  $files  paths relative to the application directory
     */
    public static function unpackCommand(string $app, array $files): string
    {
        $script = implode("\n", [
            'set -e',
            'cd '.escapeshellarg($app),
            'tmp=$(mktemp -d)',
            'trap \'rm -rf "$tmp"\' EXIT',
            'tar -xzf - -C "$tmp" --no-same-owner',
            'for f in '.implode(' ', array_map('escapeshellarg', $files)).'; do',
            '    mkdir -p -- "$(dirname -- "$f")"',
            '    cp -p -- "$tmp/$f" "$f"',
            'done',
        ]);

        return 'bash -c '.escapeshellarg($script);
    }

    /** @return array<int, string> */
    private function files(MigrationContext $c): array
    {
        return collect((array) $c->option('copy_files', []))
            ->map(fn ($file) => trim((string) $file))
            // Relative paths inside the site only.
            ->filter(fn (string $file) => $file !== '' && ! str_starts_with($file, '/') && ! str_starts_with($file, '-') && ! str_contains($file, '..'))
            ->values()
            ->all();
    }
}

<?php

use App\Migration\Steps\CopyExtraFiles;
use App\Ssh\RemoteApp;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;

/*
 * Scripts sent to servers run under `set -o pipefail`. A reader that stops
 * early (`| head`, `| grep -q`) kills the writer with SIGPIPE, and the whole
 * pipeline then counts as failed even though it found what it looked for.
 */
it('never pipes a remote command into a reader that stops early', function () {
    $offenders = [];

    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (preg_match('/\|\s*(head\b|grep\s+(-\w*q|--quiet)|sed\s[^|]*\bq\b\'?")/', $line) && ! str_starts_with(ltrim($line), '//')) {
                $offenders[] = $file->getRelativePathname().':'.($number + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});

describe('copying files that are not in git', function () {
    beforeEach(function () {
        $this->base = sys_get_temp_dir().'/fm-copy-test-'.bin2hex(random_bytes(6));

        // The old site: an ordinary directory.
        File::ensureDirectoryExists($this->base.'/old/storage/keys');
        file_put_contents($this->base.'/old/storage/oauth-private.key', 'private');
        chmod($this->base.'/old/storage/oauth-private.key', 0600);
        file_put_contents($this->base.'/old/storage/keys/firebase.json', '{"a":1}');
        file_put_contents($this->base.'/old/notes with space.txt', 'note');

        // The new site, deployed with zero downtime: storage is a link out of the release.
        File::ensureDirectoryExists($this->base.'/new/releases/1');
        File::ensureDirectoryExists($this->base.'/new/storage');
        symlink('../../storage', $this->base.'/new/releases/1/storage');
    });

    afterEach(fn () => File::deleteDirectory($this->base));

    it('writes through a symlinked storage directory without replacing it', function () {
        $files = ['storage/oauth-private.key', 'storage/keys/firebase.json', 'notes with space.txt'];

        $pipeline = CopyExtraFiles::packCommand($this->base.'/old', $files).' | '.CopyExtraFiles::unpackCommand($this->base.'/new/releases/1', $files);
        exec('bash -o pipefail -c '.escapeshellarg($pipeline).' 2>&1', $output, $exit);

        expect($exit)->toBe(0, implode("\n", $output))
            ->and(is_link($this->base.'/new/releases/1/storage'))->toBeTrue()
            ->and(file_get_contents($this->base.'/new/storage/oauth-private.key'))->toBe('private')
            ->and(fileperms($this->base.'/new/storage/oauth-private.key') & 0777)->toBe(0600)
            ->and(file_get_contents($this->base.'/new/storage/keys/firebase.json'))->toBe('{"a":1}')
            ->and(file_get_contents($this->base.'/new/releases/1/notes with space.txt'))->toBe('note');
    });

    it('fails when a chosen file is no longer there', function () {
        $files = ['storage/gone.key'];

        $pipeline = CopyExtraFiles::packCommand($this->base.'/old', $files).' | '.CopyExtraFiles::unpackCommand($this->base.'/new/releases/1', $files);
        exec('bash -o pipefail -c '.escapeshellarg($pipeline).' 2>&1', $output, $exit);

        expect($exit)->not->toBe(0)
            ->and(file_exists($this->base.'/new/storage/gone.key'))->toBeFalse();
    });
})->skip(PHP_OS_FAMILY === 'Windows', 'needs bash and tar');

describe('finding files that are not in git', function () {
    beforeEach(function () {
        $this->base = sys_get_temp_dir().'/fm-untracked-test-'.bin2hex(random_bytes(6));
        $this->sh = function (string $directory, string $script): array {
            exec('cd '.escapeshellarg($directory).' && bash -c '.escapeshellarg("set -euo pipefail\n".$script).' 2>&1', $output, $exit);

            return [$exit, $output];
        };

        // A checkout of a Laravel-shaped repository.
        $checkout = $this->base.'/site/releases/1';
        File::ensureDirectoryExists($checkout.'/storage/app');
        File::ensureDirectoryExists($checkout.'/storage/framework');
        file_put_contents($checkout.'/storage/app/.gitignore', "*\n!.gitignore\n");
        file_put_contents($checkout.'/storage/framework/.gitignore', "*\n!.gitignore\n");
        file_put_contents($checkout.'/.gitignore', "/vendor\n/node_modules\n.env\n/storage/*.key\n");
        file_put_contents($checkout.'/artisan', "<?php\n");
        ($this->sh)($checkout, 'git init -q . && git -c user.email=t@example.com -c user.name=t add -A && git -c user.email=t@example.com -c user.name=t commit -qm init');
    });

    afterEach(fn () => File::deleteDirectory($this->base));

    it('lists them for a site deployed in place', function () {
        $app = $this->base.'/site/releases/1';

        File::ensureDirectoryExists($app.'/vendor/acme');
        File::ensureDirectoryExists($app.'/storage/framework/cache');
        file_put_contents($app.'/.env', 'APP_KEY=x');
        file_put_contents($app.'/vendor/acme/a.php', '<?php');
        file_put_contents($app.'/storage/oauth-private.key', 'private');
        file_put_contents($app.'/storage/app/firebase.json', '{}');
        file_put_contents($app.'/storage/framework/cache/entry', 'x');
        file_put_contents($app.'/notes with space.txt', 'note');

        [$exit, $lines] = ($this->sh)($app, RemoteApp::untrackedScript());

        expect($exit)->toBe(0, implode("\n", $lines))
            ->and(RemoteApp::worthCopying($lines))->toEqualCanonicalizing(['storage/oauth-private.key', 'storage/app/firebase.json', 'notes with space.txt']);
    });

    it('looks inside the shared storage of a zero-downtime site, which git sees only as a link', function () {
        $site = $this->base.'/site';
        $release = $site.'/releases/1';

        // What a zero-downtime deployment leaves: storage and .env are links out of the release.
        File::deleteDirectory($release.'/storage');
        File::ensureDirectoryExists($site.'/storage/app/private');
        File::ensureDirectoryExists($site.'/storage/framework/sessions');
        File::ensureDirectoryExists($site.'/storage/logs');
        symlink('../../storage', $release.'/storage');
        file_put_contents($site.'/.env', 'APP_KEY=x');
        symlink('../../.env', $release.'/.env');
        symlink('releases/1', $site.'/current');

        file_put_contents($site.'/storage/oauth-private.key', 'private');
        file_put_contents($site.'/storage/app/private/service-account.json', '{}');
        file_put_contents($site.'/storage/app/.gitignore', "*\n");
        file_put_contents($site.'/storage/framework/sessions/abc', 'x');
        file_put_contents($site.'/storage/logs/laravel.log', 'x');

        [$exit, $lines] = ($this->sh)($site.'/current', RemoteApp::untrackedScript(['storage']));
        $files = RemoteApp::worthCopying($lines);

        expect($exit)->toBe(0, implode("\n", $lines))
            ->and($files)->toEqualCanonicalizing(['storage/oauth-private.key', 'storage/app/private/service-account.json'])
            // The link itself is never offered: copying it would copy a link, not the files.
            ->and($lines)->not->toContain('storage')
            ->and($lines)->not->toContain('.env');

        // And what it lists can be packed from the old site and unpacked into a new zero-downtime site.
        File::ensureDirectoryExists($this->base.'/new/releases/7');
        File::ensureDirectoryExists($this->base.'/new/storage');
        symlink('../../storage', $this->base.'/new/releases/7/storage');

        $pipeline = CopyExtraFiles::packCommand($site.'/current', $files).' | '.CopyExtraFiles::unpackCommand($this->base.'/new/releases/7', $files);
        exec('bash -o pipefail -c '.escapeshellarg($pipeline).' 2>&1', $output, $exit);

        expect($exit)->toBe(0, implode("\n", $output))
            ->and(file_get_contents($this->base.'/new/storage/oauth-private.key'))->toBe('private')
            ->and(file_get_contents($this->base.'/new/storage/app/private/service-account.json'))->toBe('{}')
            ->and(is_link($this->base.'/new/releases/7/storage'))->toBeTrue();
    });

    it('still answers when the directory is not a git checkout', function () {
        File::ensureDirectoryExists($this->base.'/plain/storage');
        file_put_contents($this->base.'/plain/storage/oauth-private.key', 'private');

        [$exit, $lines] = ($this->sh)($this->base.'/plain', 'export GIT_CEILING_DIRECTORIES='.escapeshellarg($this->base)."\n".RemoteApp::untrackedScript(['storage', 'missing']));

        expect($exit)->toBe(0, implode("\n", $lines))
            ->and(RemoteApp::worthCopying($lines))->toBe(['storage/oauth-private.key']);
    });
})->skip(PHP_OS_FAMILY === 'Windows' || ! trim((string) shell_exec('command -v git')), 'needs bash and git');

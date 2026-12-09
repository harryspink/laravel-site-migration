<?php

use App\Migration\SiteProbe;
use App\Migration\TrafficCheck;
use App\Ssh\RemoteApp;
use App\Ssh\SitePaths;
use App\Ssh\SshConnection;
use App\Ssh\SshException;
use App\Ssh\SshResult;
use Illuminate\Support\Facades\File;

/**
 * A new site whose web server serves whatever is published on it, and a public
 * internet in which each name leads to the new server, the old one, or nowhere.
 */
function visitors(array $routes): array
{
    $site = new class extends RemoteApp
    {
        public array $files = [];

        public array $log = [];

        public bool $writable = true;

        public function __construct() {}

        public function publish(string $path, string $content): void
        {
            if (! $this->writable) {
                throw new SshException('Permission denied');
            }

            $this->files['/'.$path] = $content;
            $this->log[] = 'publish';
        }

        public function unpublish(string $path): void
        {
            unset($this->files['/'.$path]);
            $this->log[] = 'unpublish';
        }
    };

    $probe = new class($site, $routes) extends SiteProbe
    {
        public array $asked = [];

        public function __construct(private $site, private array $routes) {}

        public function publicGet(string $url): ?array
        {
            $this->asked[] = $url;
            $route = $this->routes[parse_url($url, PHP_URL_HOST)] ?? null;
            $route = is_array($route) ? ($route[parse_url($url, PHP_URL_SCHEME)] ?? null) : $route;
            $path = parse_url($url, PHP_URL_PATH);

            return match (true) {
                $route === null => null,
                $route === 'new' => isset($this->site->files[$path])
                    ? ['status' => 200, 'body' => $this->site->files[$path]."\n"]
                    : ['status' => 404, 'body' => 'Not Found'],
                $route === 'boom' => throw new RuntimeException('the internet broke'),
                default => ['status' => $route, 'body' => 'something else entirely'],
            };
        }
    };

    return [$site, $probe, new TrafficCheck($probe)];
}

it('tells which names lead to the new server by asking for a file only it has', function () {
    [$site, $probe, $check] = visitors([
        'moved.example.com' => 'new',
        'old.example.com' => 503,
        'page.example.com' => 200,
        'blocked.example.com' => 403,
        'limited.example.com' => 429,
        'https-only.example.com' => ['https' => 'new'],
    ]);

    $results = $check->reaching($site, ['moved.example.com', 'old.example.com', 'page.example.com', 'blocked.example.com', 'limited.example.com', 'gone.example.com', 'https-only.example.com', 'moved.example.com']);

    expect($results)->toBe([
        'moved.example.com' => ['reaches' => true, 'status' => 200],
        'old.example.com' => ['reaches' => false, 'status' => 503],
        // A 200 with other content is the old application (or a proxy's own page), not the new server.
        'page.example.com' => ['reaches' => false, 'status' => 200],
        'blocked.example.com' => ['reaches' => null, 'status' => 403],
        'limited.example.com' => ['reaches' => null, 'status' => 429],
        'gone.example.com' => ['reaches' => null, 'status' => null],
        'https-only.example.com' => ['reaches' => true, 'status' => 200],
    ])
        // The file is placed once, asked for over plain HTTP first, and removed afterwards.
        ->and($site->log)->toBe(['publish', 'unpublish'])
        ->and($site->files)->toBe([])
        ->and($probe->asked[0])->toMatch('#^http://moved\.example\.com/\.well-known/forge-migrator/[a-z0-9]{40}\.txt$#')
        ->and($probe->asked[1])->toStartWith('http://old.example.com/.well-known/forge-migrator/')
        ->and($probe->asked[2])->toStartWith('https://old.example.com/.well-known/forge-migrator/');
});

it('uses a new file name every time, so that nothing in between can answer from a cache', function () {
    [$site, $probe, $check] = visitors(['a.example.com' => 'new']);

    $check->reaching($site, ['a.example.com']);
    $check->reaching($site, ['a.example.com']);

    expect($probe->asked[0])->not->toBe($probe->asked[1]);
});

it('removes the file even when asking goes wrong', function () {
    [$site, , $check] = visitors(['a.example.com' => 'boom']);

    expect(fn () => $check->reaching($site, ['a.example.com']))->toThrow(RuntimeException::class, 'the internet broke')
        ->and($site->log)->toBe(['publish', 'unpublish'])
        ->and($site->files)->toBe([]);
});

it('asks nothing when the file cannot be placed, and when there is nothing to ask', function () {
    [$site, $probe, $check] = visitors(['a.example.com' => 'new']);

    expect($check->reaching($site, []))->toBe([])
        ->and($site->log)->toBe([]);

    $site->writable = false;
    $results = $check->reaching($site, ['a.example.com']);

    expect($results['a.example.com']['reaches'])->toBeNull()
        ->and($results['a.example.com']['error'])->toBe('the test file could not be placed on the new server (Permission denied)')
        ->and($probe->asked)->toBe([])
        ->and($site->log)->toBe([]);
});

it('puts a result in words', function (array $result, string $words) {
    expect(TrafficCheck::describe($result))->toBe($words);
})->with([
    [['reaches' => true, 'status' => 200], 'reached the new server'],
    [['reaches' => false, 'status' => 503], 'answered 503, which is the old server\'s maintenance page'],
    [['reaches' => false, 'status' => 200], 'answered 200, not from the new server'],
    [['reaches' => false, 'status' => 404], 'answered 404, not from the new server'],
    [['reaches' => null, 'status' => 403], 'was refused with 403 before it reached either server, so this could not be checked'],
    [['reaches' => null, 'status' => null], 'got no answer'],
    [['reaches' => null, 'status' => null, 'error' => 'the test file could not be placed on the new server (Permission denied)'], 'could not be made: the test file could not be placed on the new server (Permission denied)'],
]);

it('places the file under the web directory and takes it away again, on a real file system', function (string $layout) {
    $base = sys_get_temp_dir().'/fm-publish-test-'.bin2hex(random_bytes(6));
    $root = $base.'/home/forge/example.com';
    $app = $layout === 'zero downtime' ? $root.'/current' : $root;

    // A zero-downtime site: "current" is a link to the release.
    File::ensureDirectoryExists($root.'/releases/1/public/.well-known');
    file_put_contents($root.'/releases/1/public/.well-known/security.txt', 'Contact: someone');
    $layout === 'zero downtime' ? symlink('releases/1', $root.'/current') : File::copyDirectory($root.'/releases/1', $root);

    // The scripts as they are sent to a server, run here by bash under the same wrapper.
    $ssh = new class('localhost', 22, 'forge', '/dev/null', '/dev/null') extends SshConnection
    {
        public function tryRun(string $script, ?int $timeout = null): SshResult
        {
            exec('bash -c '.escapeshellarg("set -euo pipefail\n__fm_main() {\n{$script}\n}\n__fm_main </dev/null\n").' 2>&1', $output, $exit);

            return new SshResult($exit, implode("\n", $output), '');
        }
    };

    $site = new RemoteApp($ssh, new SitePaths('forge', $root, $app, 'php8.4', '/', '/public'));

    try {
        $site->publish('.well-known/forge-migrator/abc.txt', "it's a token");

        expect(file_get_contents($app.'/public/.well-known/forge-migrator/abc.txt'))->toBe("it's a token");

        $site->unpublish('.well-known/forge-migrator/abc.txt');

        // Its own folder goes with it; what else lives in .well-known stays.
        expect(file_exists($app.'/public/.well-known/forge-migrator'))->toBeFalse()
            ->and(file_get_contents($app.'/public/.well-known/security.txt'))->toBe('Contact: someone');

        // Taking away what is not there is not an error.
        $site->unpublish('.well-known/forge-migrator/abc.txt');

        // A web directory that cannot be written to is reported, not passed over.
        chmod($app.'/public/.well-known', 0555);

        expect(fn () => $site->publish('.well-known/forge-migrator/def.txt', 'def'))->toThrow(SshException::class);
    } finally {
        @chmod($app.'/public/.well-known', 0755);
        File::deleteDirectory($base);
    }
})->with(['zero downtime', 'plain']);

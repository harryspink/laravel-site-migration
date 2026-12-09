<?php

use App\Migration\SiteProbe;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Answer requests by URL and remember which were made.
 *
 * @param  array<string, array{0: int, 1?: string}>  $answers  URL => [status, Location]
 */
function siteAnswers(array $answers): ArrayObject
{
    $asked = new ArrayObject;

    Http::fake(function (Request $request) use ($answers, $asked) {
        $asked[] = $request->url();
        [$status, $location] = ($answers[$request->url()] ?? [404]) + [1 => null];

        return Http::response('', $status, $location ? ['Location' => $location] : []);
    });

    return $asked;
}

it('reports the status of a page asked of one particular server', function () {
    $asked = siteAnswers(['https://shop.example.com/' => [503]]);

    expect((new SiteProbe)->status('203.0.113.10', 'shop.example.com', '/', https: true))->toBe(503)
        ->and($asked->getArrayCopy())->toBe(['https://shop.example.com/']);
});

it('follows a redirect to the www twin, which Nginx sends whether the site is up or down', function () {
    $asked = siteAnswers([
        'http://example.com/' => [301, 'https://www.example.com/'],
        'https://www.example.com/' => [503],
    ]);

    expect((new SiteProbe)->status('203.0.113.10', 'example.com'))->toBe(503)
        ->and($asked->getArrayCopy())->toBe(['http://example.com/', 'https://www.example.com/']);
});

it('follows a redirect to another page of the same site', function () {
    $asked = siteAnswers([
        'https://shop.example.com/' => [302, '/login'],
        'https://shop.example.com/login' => [200],
    ]);

    expect((new SiteProbe)->status('203.0.113.10', 'shop.example.com', '/', https: true))->toBe(200)
        ->and($asked)->toHaveCount(2);
});

it('does not follow a redirect that leaves the site', function (string $location) {
    $asked = siteAnswers(['https://shop.example.com/' => [302, $location]]);

    expect((new SiteProbe)->status('203.0.113.10', 'shop.example.com', '/', https: true))->toBe(302)
        ->and($asked)->toHaveCount(1);
})->with([
    'another domain' => ['https://status.example.org/maintenance'],
    'a look-alike domain' => ['https://shop.example.com.evil.test/'],
    'a protocol-relative URL' => ['//elsewhere.test/'],
    'an unusual port' => ['https://shop.example.com:8443/'],
    'not http' => ['ftp://shop.example.com/'],
]);

it('gives up on a redirect loop and reports the redirect', function () {
    $asked = siteAnswers(['https://shop.example.com/' => [302, '/']]);

    expect((new SiteProbe)->status('203.0.113.10', 'shop.example.com', '/', https: true))->toBe(302)
        ->and($asked)->toHaveCount(6);
});

it('reports no answer when the server cannot be reached, at any hop', function () {
    Http::fake(function (Request $request) {
        if (str_starts_with($request->url(), 'https://')) {
            throw new ConnectionException('Connection refused');
        }

        return Http::response('', 301, ['Location' => 'https://shop.example.com/']);
    });

    expect((new SiteProbe)->status('203.0.113.10', 'shop.example.com', '/', https: true))->toBeNull()
        ->and((new SiteProbe)->status('203.0.113.10', 'shop.example.com'))->toBeNull();
});

it('knows a hostname and its www twin as the same site', function () {
    expect(SiteProbe::ownHosts('Example.com'))->toBe(['example.com', 'www.example.com'])
        ->and(SiteProbe::ownHosts('www.example.com'))->toBe(['www.example.com', 'example.com']);
});

// ----- asking the way a visitor would ---------------------------------------------

it('fetches a public URL wherever DNS leads, following redirects within the site', function () {
    $pinned = [];

    Http::fake(function (Request $request, array $options) use (&$pinned) {
        $pinned[] = $options['curl'] ?? [];

        return match ($request->url()) {
            'http://example.com/.well-known/forge-migrator/abc.txt' => Http::response('', 301, ['Location' => 'https://www.example.com/.well-known/forge-migrator/abc.txt']),
            'https://www.example.com/.well-known/forge-migrator/abc.txt' => Http::response("abc\n", 200),
            default => Http::response('', 404),
        };
    });

    expect((new SiteProbe)->publicGet('http://example.com/.well-known/forge-migrator/abc.txt'))->toBe(['status' => 200, 'body' => "abc\n"])
        // No request is pinned to an address: the answer is whatever the public gets.
        ->and($pinned)->toBe([[], []]);
});

it('does not follow a public URL off the site', function () {
    $asked = siteAnswers(['http://example.com/x' => [302, 'https://login.example.org/']]);

    expect((new SiteProbe)->publicGet('http://example.com/x'))->toBe(['status' => 302, 'body' => ''])
        ->and($asked)->toHaveCount(1);
});

it('keeps only the start of a long public answer', function () {
    Http::fake(fn () => Http::response(str_repeat('a', 10000), 200));

    expect(strlen((new SiteProbe)->publicGet('http://example.com/y')['body']))->toBe(4096);
});

it('reports nothing for a public URL that does not answer', function () {
    Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

    expect((new SiteProbe)->publicGet('http://example.com/x'))->toBeNull();
});

it('tells from a name\'s addresses what it leads to', function (array $ips, string $front) {
    expect(SiteProbe::front($ips, '203.0.113.10', '203.0.113.20'))->toBe($front);
})->with([
    'no A record' => [[], 'none'],
    'the old server' => [['203.0.113.10'], 'old'],
    'the new server' => [['203.0.113.20'], 'new'],
    'both, mid-switch' => [['203.0.113.10', '203.0.113.20'], 'new'],
    'Cloudflare' => [['188.114.97.5', '188.114.96.5'], 'cloudflare'],
    'Cloudflare, another range' => [['104.21.30.1', '172.67.140.2'], 'cloudflare'],
    'some other proxy' => [['198.51.100.7'], 'proxy'],
]);

it('does not mistake a server for the other when only one address is known', function () {
    expect(SiteProbe::front(['203.0.113.20'], '203.0.113.10', null))->toBe('proxy')
        ->and(SiteProbe::front(['203.0.113.10'], '203.0.113.10', null))->toBe('old')
        ->and(SiteProbe::front(['203.0.113.10'], null, ''))->toBe('proxy');
});

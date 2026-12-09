<?php

use App\Forge\ForgeClient;
use App\Forge\ForgeException;
use App\Forge\ForgeTimeoutException;
use App\Support\KeepAlive;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

function forge(int $perMinute = 50): ForgeClient
{
    return new ForgeClient('https://forge.test/api', 'secret-token', 'acme', $perMinute, 5, 30);
}

function resource(int $id, array $attributes = [], string $type = 'servers'): array
{
    return ['id' => (string) $id, 'type' => $type, 'attributes' => $attributes];
}

it('flattens a JSON:API resource into attributes, id, type and relationship ids', function () {
    $flat = ForgeClient::flatten([
        'id' => '42',
        'type' => 'sites',
        'attributes' => ['name' => 'shop.example.com', 'isolated' => false],
        'relationships' => [
            'server' => ['data' => ['id' => '7', 'type' => 'servers']],
            'tags' => ['data' => [['id' => '1', 'type' => 'tags'], ['id' => '2', 'type' => 'tags']]],
            'database' => ['data' => null],
        ],
    ]);

    expect($flat)->toBe([
        'name' => 'shop.example.com',
        'isolated' => false,
        'id' => 42,
        '_type' => 'sites',
        '_rel' => ['server' => 7, 'tags' => [1, 2], 'database' => null],
    ]);
});

it('leaves a plain array alone when flattening', function () {
    expect(ForgeClient::flatten(['content' => 'APP_NAME=Shop']))->toBe(['content' => 'APP_NAME=Shop']);
});

it('sends the token, asks for JSON and uses the organisation in the path', function () {
    Http::fake(['*' => Http::response(['data' => []])]);

    forge()->servers();

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://forge.test/api/orgs/acme/servers')
        && $request->hasHeader('Authorization', 'Bearer secret-token')
        && $request->hasHeader('Accept', 'application/json'));
});

it('follows cursor pagination to the end', function () {
    Http::fake(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match ($query['page']['cursor'] ?? null) {
            null => Http::response(['data' => [resource(1), resource(2)], 'meta' => ['next_cursor' => 'abc']]),
            'abc' => Http::response(['data' => [resource(3)], 'meta' => ['next_cursor' => 'def']]),
            'def' => Http::response(['data' => [resource(4)], 'meta' => ['next_cursor' => null]]),
        };
    });

    expect(array_column(forge()->servers(), 'id'))->toBe([1, 2, 3, 4]);
    Http::assertSentCount(3);
});

it('follows page-number pagination to the end', function () {
    Http::fake(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $page = (int) ($query['page'] ?? 1);

        return Http::response([
            'data' => [resource($page)],
            'links' => ['next' => $page < 3 ? 'https://forge.test/next' : null],
            'meta' => ['current_page' => $page],
        ]);
    });

    expect(array_column(forge()->servers(), 'id'))->toBe([1, 2, 3]);
});

it('does not loop for ever when a cursor repeats', function () {
    Http::fake(['*' => Http::response(['data' => [resource(1)], 'meta' => ['next_cursor' => 'same']])]);

    expect(count(forge()->servers()))->toBeLessThanOrEqual(3);
});

it('waits as long as Forge asks when rate limited, then carries on', function () {
    Http::fakeSequence()
        ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '17'])
        ->push(['data' => [resource(1)]]);

    expect(forge()->servers())->toHaveCount(1);

    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 17);
});

it('gives up on rate limiting after six attempts', function () {
    Http::fake(['*' => Http::response(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '1'])]);

    expect(fn () => forge()->servers())->toThrow(ForgeException::class);
    Http::assertSentCount(6);
});

it('stays under its own request budget', function () {
    Http::fake(['*' => Http::response(['data' => []])]);
    $forge = forge(perMinute: 3);

    $forge->servers();
    $forge->servers();
    $forge->servers();
    Sleep::assertNeverSlept();

    // The fourth request in the same minute waits for the window to reopen.
    $forge->servers();
    Sleep::assertSleptTimes(1);
    Http::assertSentCount(4);
});

it('repeats a read after a server error', function () {
    Http::fakeSequence()->push(null, 502)->push(['data' => [resource(1)]]);

    expect(forge()->servers())->toHaveCount(1);
    Http::assertSentCount(2);
});

it('never repeats a change after a server error', function () {
    Http::fake(['*' => Http::response(['message' => 'Server Error'], 500)]);

    expect(fn () => forge()->createDatabase(1, 'shop'))->toThrow(ForgeException::class, 'Server Error');
    Http::assertSentCount(1);
});

it('sends a change exactly once even when the connection drops', function () {
    $sent = 0;

    Http::fake(function () use (&$sent) {
        $sent++;

        throw new ConnectionException('Connection reset');
    });

    expect(fn () => forge()->deploy(1, 2))->toThrow(ForgeException::class, 'Could not reach Forge');
    expect($sent)->toBe(1);
});

it('retries a read when the connection drops', function () {
    $sent = 0;

    Http::fake(function () use (&$sent) {
        $sent++;

        if ($sent < 3) {
            throw new ConnectionException('Connection reset');
        }

        return Http::response(['data' => [resource(1)]]);
    });

    expect(forge()->servers())->toHaveCount(1)->and($sent)->toBe(3);
});

it('reports validation errors in the message', function () {
    Http::fake(['*' => Http::response(['message' => 'The given data was invalid.', 'errors' => ['name' => ['The name has already been taken.']]], 422)]);

    try {
        forge()->createDatabase(1, 'shop');
        $this->fail('Expected a ForgeException.');
    } catch (ForgeException $e) {
        expect($e->isValidation())->toBeTrue()
            ->and($e->isNotFound())->toBeFalse()
            ->and($e->getMessage())->toContain('The name has already been taken.')
            ->and($e->errors)->toHaveKey('name');
    }
});

it('returns null for a domain with no active certificate', function () {
    Http::fake(['*' => Http::response(['message' => 'Not found'], 404)]);

    expect(forge()->activeCertificate(1, 2, 3))->toBeNull();
});

it('refuses to send anything without a token and an organisation', function () {
    Http::fake();
    $forge = new ForgeClient('https://forge.test/api', null, null);

    expect($forge->isConfigured())->toBeFalse()
        ->and(fn () => $forge->servers())->toThrow(ForgeException::class, 'not configured');

    Http::assertNothingSent();
});

it('polls until a check passes', function () {
    $calls = 0;

    $result = forge()->waitUntil(function () use (&$calls) {
        return ++$calls >= 3 ? 'ready' : null;
    }, 60, 'the thing');

    expect($result)->toBe('ready')->and($calls)->toBe(3);
    Sleep::assertSleptTimes(2);
});

it('times out a wait that never passes, naming what it waited for', function () {
    expect(fn () => forge()->waitUntil(fn () => null, 30, 'the site to be installed'))
        ->toThrow(ForgeTimeoutException::class, 'the site to be installed');
});

it('treats a 404 as gone and anything else as still there', function () {
    $calls = 0;

    forge()->waitUntilGone(function () use (&$calls) {
        if (++$calls >= 2) {
            throw new ForgeException('gone', 404);
        }

        return ['id' => 1];
    }, 60, 'the site');

    expect($calls)->toBe(2);

    expect(fn () => forge()->waitUntilGone(fn () => throw new ForgeException('boom', 500), 60, 'the site'))
        ->toThrow(ForgeException::class, 'boom');
});

it('shows signs of life while it waits on Forge', function () {
    $beats = 0;
    KeepAlive::using(function () use (&$beats) {
        $beats++;
    });

    try {
        $polls = 0;
        $result = app(ForgeClient::class)->waitUntil(function () use (&$polls) {
            return ++$polls >= 3 ? 'ready' : null;
        }, 300, 'something slow');
    } finally {
        KeepAlive::using(null);
    }

    expect($result)->toBe('ready')
        ->and($polls)->toBe(3)
        ->and($beats)->toBe(1);
});

it('reads the ways Forge may say that an integration is on or off', function (mixed $value, bool $expected) {
    expect(ForgeClient::recognised($value))->toBeTrue()
        ->and(ForgeClient::truthy($value))->toBe($expected);
})->with([
    [true, true], ['true', true], ['1', true], [1, true], ['on', true], ['enabled', true], ['Active', true], ['running', true],
    [false, false], ['false', false], ['0', false], [0, false], ['off', false], ['', false], [null, false], ['disabled', false], ['inactive', false], ['stopped', false],
]);

it('stops instead of guessing when Forge describes an integration in words it does not know', function () {
    Http::fake(['*/integrations/horizon' => Http::response(['data' => ['id' => '1', 'type' => 'horizonIntegrations', 'attributes' => ['enabled' => 'provisioning', 'horizon_installed' => true]]])]);

    expect(fn () => app(ForgeClient::class)->integration(1, 11, 'horizon'))
        ->toThrow(ForgeException::class, 'Forge describes the state of horizon on site 11 as "provisioning"');
});

it('reads an integration that is described with the word enabled as on', function () {
    Http::fake(['*/integrations/horizon' => Http::response(['data' => ['id' => '1', 'type' => 'horizonIntegrations', 'attributes' => ['enabled' => 'enabled', 'horizon_installed' => true]]])]);

    expect(app(ForgeClient::class)->integration(1, 11, 'horizon')['enabled'])->toBeTrue();
});

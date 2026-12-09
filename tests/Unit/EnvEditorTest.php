<?php

use App\Migration\EnvEditor;
use App\Migration\TargetPlan;

$env = <<<'ENV'
APP_NAME="My App"
APP_KEY=base64:abc123==
# Database
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=shop
DB_USERNAME=forge
DB_PASSWORD="p@ss \"quoted\" #notcomment"

MAIL_FROM_NAME="${APP_NAME}"
EMPTY=
export EXPORTED=yes
INLINE=value # a comment
SINGLE='single $quoted'
PRIVATE_KEY="-----BEGIN KEY-----
line two
-----END KEY-----"
AFTER=after
ENV;

it('reads quoted, unquoted, exported and multi-line values', function () use ($env) {
    $editor = EnvEditor::make($env);

    expect($editor->get('APP_NAME'))->toBe('My App')
        ->and($editor->get('DB_PASSWORD'))->toBe('p@ss "quoted" #notcomment')
        ->and($editor->get('EMPTY'))->toBe('')
        ->and($editor->get('EXPORTED'))->toBe('yes')
        ->and($editor->get('INLINE'))->toBe('value')
        ->and($editor->get('SINGLE'))->toBe('single $quoted')
        ->and($editor->get('PRIVATE_KEY'))->toBe("-----BEGIN KEY-----\nline two\n-----END KEY-----")
        ->and($editor->get('AFTER'))->toBe('after')
        ->and($editor->get('MISSING'))->toBeNull();
});

it('changes only the lines for the keys that are set', function () use ($env) {
    $result = EnvEditor::make($env)->set('DB_PASSWORD', 'newsecret')->set('DB_HOST', '127.0.0.1')->toString();

    $before = explode("\n", $env);
    $after = explode("\n", rtrim($result, "\n"));

    $changed = array_keys(array_diff_assoc($before, $after));

    expect($after)->toHaveCount(count($before))
        ->and(array_map(fn ($i) => $before[$i], $changed))->toBe(['DB_HOST=localhost', 'DB_PASSWORD="p@ss \"quoted\" #notcomment"'])
        ->and($after)->toContain('DB_HOST=127.0.0.1', 'DB_PASSWORD=newsecret', '# Database', 'MAIL_FROM_NAME="${APP_NAME}"');
});

it('appends a key that is missing and updates every duplicate', function () {
    $editor = EnvEditor::make("A=1\nB=2\nA=3\n")->set('A', '9')->set('C', 'has space');

    expect($editor->toString())->toBe("A=9\nB=2\nA=9\nC=\"has space\"\n")
        ->and($editor->get('C'))->toBe('has space');
});

it('round-trips awkward values through its own quoting', function (string $value) {
    $written = EnvEditor::make('')->set('K', $value)->toString();

    expect(EnvEditor::make($written)->get('K'))->toBe($value);
})->with(['plain', 'with space', 'do$$ar', 'quo"te', 'back\\slash', 'hash # mark', '', "line\nbreak"]);

it('reports which keys differ between two files', function () {
    expect(EnvEditor::changedKeys("A=1\nB=2\nC=3\n", "A=1\nB=\"2\"\nC=4\nD=5\n"))->toBe(['C', 'D']);
});

it('rewrites only the database connection for the new site', function () use ($env) {
    $rewritten = TargetPlan::rewriteEnv($env, ['name' => 'shop', 'user' => 'shop', 'password' => 'Abc123']);

    expect(EnvEditor::changedKeys($env, $rewritten))->toEqualCanonicalizing(['DB_HOST', 'DB_USERNAME', 'DB_PASSWORD'])
        ->and(EnvEditor::make($rewritten)->get('APP_KEY'))->toBe('base64:abc123==')
        ->and(EnvEditor::make($rewritten)->get('DB_HOST'))->toBe('127.0.0.1');
});

it('gives a site that used the shared forge user a dedicated one', function () {
    expect(TargetPlan::defaultDatabase("DB_DATABASE=my-shop\nDB_USERNAME=forge\n"))->toBe(['name' => 'my-shop', 'user' => 'my_shop'])
        ->and(TargetPlan::defaultDatabase("DB_DATABASE=shop\nDB_USERNAME=shopuser\n"))->toBe(['name' => 'shop', 'user' => 'shopuser']);
});

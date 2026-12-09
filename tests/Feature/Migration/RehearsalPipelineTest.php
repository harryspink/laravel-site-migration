<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Forge\ForgeClient;
use App\Migration\Steps\AddAliasDomains;
use App\Migration\Steps\CopySiteSettings;
use App\Migration\Steps\CreateTargetDatabase;
use App\Migration\Steps\CreateTargetSite;
use App\Migration\Steps\DeployTarget;
use App\Migration\Steps\ImportTrialDatabase;
use App\Migration\Steps\WriteEnvironment;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

test('a rehearsal builds a dormant copy of the site on the new server and only reads the old one', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    $sourceBefore = $lab->sourceState();
    $bystandersBefore = $lab->bystanders();
    $start = $lab->timeline->mark();

    $run = $lab->succeed(RunType::Rehearsal);

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($run->steps()->whereNotIn('status', [StepStatus::Done, StepStatus::Skipped])->count())->toBe(0);

    // ---- database and database user ------------------------------------
    $databases = $forge->requests('POST', $lab->targetServerPath().'/database/schemas');
    $users = $forge->requests('POST', $lab->targetServerPath().'/database/users');

    expect($databases)->toHaveCount(1)
        ->and($databases[0]['body'])->toBe(['name' => FakeForge::DATABASE])
        ->and($users)->toHaveCount(1);

    $database = $forge->databasesOn(FakeForge::TARGET_SERVER)->firstWhere('name', FakeForge::DATABASE);
    $password = $users[0]['body']['password'];

    expect($users[0]['body'])->toMatchArray(['name' => FakeForge::DATABASE, 'database_ids' => [$database['id']]])
        ->and(array_keys($users[0]['body']))->toEqualCanonicalizing(['name', 'password', 'database_ids'])
        ->and(strlen($password))->toBeGreaterThanOrEqual(24)
        ->and($password)->not->toBe(FakeForge::SOURCE_DB_PASSWORD);

    $user = $forge->databaseUsersOn(FakeForge::TARGET_SERVER)->firstWhere('name', FakeForge::DATABASE);

    expect($lab->migration->stateGet('target.database_id'))->toBe($database['id'])
        ->and($lab->migration->stateGet('target.database_user_id'))->toBe($user['id'])
        ->and($lab->migration->stateGet('target.db'))->toBe(['name' => FakeForge::DATABASE, 'user' => FakeForge::DATABASE, 'password' => $password]);

    // ---- the site -------------------------------------------------------
    $sites = $forge->requests('POST', $lab->targetServerPath().'/sites');

    expect($sites)->toHaveCount(1)
        ->and($sites[0]['body'])->toBe([
            'type' => 'laravel',
            'domain_mode' => 'custom',
            'name' => FakeForge::DOMAIN,
            'www_redirect_type' => 'none',
            'allow_wildcard_subdomains' => false,
            'web_directory' => '/public',
            'is_isolated' => false,
            'php_version' => 'php84',
            'zero_downtime_deployments' => false,
            'source_control_provider' => 'github',
            'repository' => 'acme/shop',
            'branch' => 'main',
            'database_id' => $database['id'],
            'database_user_id' => $user['id'],
            'install_composer_dependencies' => true,
            'push_to_deploy' => false,
        ]);

    $site = $lab->targetSite();

    // Forge reports directories as full paths, but was sent "/public": the new site is laid out like the old one.
    $old = app(ForgeClient::class)->site(FakeForge::SOURCE_SITE);
    $new = app(ForgeClient::class)->site($site['id']);

    expect($old['root_directory'])->toBe('/home/forge/'.FakeForge::DOMAIN)
        ->and($old['web_directory'])->toBe('/home/forge/'.FakeForge::DOMAIN.'/public')
        ->and($old['php_version'])->toBe('PHP 8.4')
        ->and($old['repository']['provider'])->toBe('GitHub')
        ->and(Arr::only($new, ['root_directory', 'web_directory']))->toBe(Arr::only($old, ['root_directory', 'web_directory']));

    expect($lab->migration->target_site_id)->toBe($site['id'])
        ->and($lab->migration->stateGet('target.site_id'))->toBe($site['id'])
        ->and($site['server_id'])->toBe(FakeForge::TARGET_SERVER)
        ->and($site['php_version'])->toBe($lab->sourceSite()['php_version'])
        ->and($site['isolated'])->toBeFalse()
        ->and($site['zero_downtime_deployments'])->toBeFalse()
        ->and($forge->sitesOn(FakeForge::TARGET_SERVER)->pluck('name')->all())->toEqualCanonicalizing(['other.example.org', FakeForge::DOMAIN]);

    // Alias domain, redirect rule, certificate and deployment script came along.
    expect(collect($site['domains'])->pluck('type', 'name')->all())->toBe([FakeForge::DOMAIN => 'primary', FakeForge::ALIAS => 'alias'])
        ->and(collect($site['redirect_rules'])->map(fn (array $rule) => Arr::only($rule, ['from', 'to', 'type']))->values()->all())->toBe([['from' => '/old-shop', 'to' => '/shop', 'type' => 'permanent']])
        ->and($forge->activeCertificate($site['id'], FakeForge::DOMAIN))->not->toBeNull()
        ->and($site['script']['content'])->toBe($lab->sourceSite()['script']['content'])
        ->and($lab->targetApp()->commit)->toBe($lab->sourceApp()->commit);

    // ---- .env: only the database connection differs --------------------
    $changed = MigrationLab::changedEnvLines($lab->sourceSite()['env'], $site['env']);

    expect(array_keys($changed))->each->toBeIn(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'])
        ->and($changed)->toHaveKeys(['DB_USERNAME', 'DB_PASSWORD'])
        ->and($changed['DB_USERNAME'][1])->toBe('DB_USERNAME='.FakeForge::DATABASE)
        ->and($changed['DB_PASSWORD'][1])->toBe('DB_PASSWORD='.$password)
        ->and($changed['DB_HOST'][1] ?? 'DB_HOST=127.0.0.1')->toBe('DB_HOST=127.0.0.1')
        ->and($site['env'])->toContain('DB_DATABASE='.FakeForge::DATABASE."\n")
        ->and($site['env'])->not->toContain(FakeForge::SOURCE_DB_PASSWORD)
        ->and($lab->targetApp()->env)->toBe($site['env'])
        ->and($lab->targetApp()->databaseError())->toBeNull();

    // ---- the trial import ----------------------------------------------
    $copies = $lab->servers->pipelines('pipeline.copy');

    expect($copies)->toHaveCount(1)
        ->and($copies[0])->toMatchArray(['from' => FakeForge::SOURCE_IP, 'to' => FakeForge::TARGET_IP, 'exit' => 0])
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        ->and($lab->target->databases[FakeForge::DATABASE]['views'])->toBe(['monthly_revenue'])
        ->and($lab->target->databases[FakeForge::DATABASE]['routines'])->toBe([['PROCEDURE', 'archive_orders']])
        ->and($lab->target->databases[FakeForge::DATABASE]['triggers'])->toBe(['orders_after_insert'])
        ->and($lab->target->databases[FakeForge::DATABASE]['events'])->toBe(['prune_carts'])
        ->and($lab->step($run, ImportTrialDatabase::class)->status)->toBe(StepStatus::Done)
        ->and($lab->migration->stateGet('target.import.tables'))->toBe(5)
        ->and($lab->migration->stateGet('target.import.rows'))->toBe(181455);

    // The copy happened while the new site could not serve a request.
    $maintenanceOn = $lab->when($lab->forge('POST', $lab->targetSitePath().'/integrations/laravel-maintenance'), 'the new site put in maintenance mode');
    $copied = $lab->when($lab->pipeline('pipeline.copy'), 'the database copy');
    $maintenanceOff = $lab->when($lab->forge('DELETE', $lab->targetSitePath().'/integrations/laravel-maintenance'), 'the new site taken out of maintenance mode');

    expect($maintenanceOn)->toBeLessThan($copied)->and($copied)->toBeLessThan($maintenanceOff);

    // ---- the new site is dormant, and was never anything else ---------
    expect($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($lab->probe->status(FakeForge::TARGET_IP, FakeForge::DOMAIN, '/', true))->toBe(200);

    // ---- the old site and its server were only read --------------------
    expect($forge->writeLines($forge->sourceSitePath().'*'))->toBe([])
        ->and($forge->writeLines('/orgs/'.FakeForge::ORG.'/sites/*'))->toBe([])
        ->and($forge->writeLines($lab->sourceServerPath().'*'))->toBe(['POST '.$lab->sourceServerPath().'/ssh-keys'])
        ->and($forge->requests('POST', $lab->sourceServerPath().'/ssh-keys')[0]['body'])->toBe(['name' => 'forge-migrator', 'key' => $lab->publicKey(), 'user' => 'forge'])
        ->and($lab->sourceState())->toBe($sourceBefore);

    $readOnly = ['reachable', 'app.exists', 'app.inspect', 'mysql.open', 'mysql.close', 'mysql.query', 'mysql.gtid-check', 'mysql.dry-run-dump', 'pipeline.dump'];

    expect(array_values(array_unique(array_column($lab->source->scripts, 'kind'))))->each->toBeIn($readOnly)
        ->and($lab->source->sql())->each->toMatch('/^(SELECT|SHOW|CHECKSUM TABLE) /')
        ->and($lab->credentialFilesLeftOn($lab->source))->toBe([])
        ->and($lab->credentialFilesLeftOn($lab->target))->toBe([]);

    // ---- nothing else on the new server was touched --------------------
    expect($lab->bystanders())->toBe($bystandersBefore)
        ->and($forge->requests(null, '*/sites/'.FakeForge::OTHER_SITE.'*', $start)->all())->toBe([])
        ->and($forge->writeLines($lab->targetServerPath().'/database/*/'.'*'))->toBe([]);
});

test('a rehearsal copies isolation, the isolated user and zero-downtime deployments to the new site', function () {
    $lab = $this->lab = MigrationLab::boot(['isolated' => true, 'zero_downtime' => true]);
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();

    $lab->succeed(RunType::Rehearsal);

    $sites = $forge->requests('POST', $lab->targetServerPath().'/sites');

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($sites)->toHaveCount(1)
        ->and($sites[0]['body'])->toMatchArray([
            'name' => FakeForge::DOMAIN,
            'is_isolated' => true,
            'isolated_user' => 'acme',
            'php_version' => 'php84',
            'zero_downtime_deployments' => true,
            'shared_paths' => [['from' => 'storage', 'to' => 'storage']],
            'push_to_deploy' => false,
        ]);

    $site = $lab->targetSite();

    expect($site['isolated'])->toBeTrue()
        ->and($site['user'])->toBe('acme')
        ->and($site['zero_downtime_deployments'])->toBeTrue()
        ->and($lab->targetApp()->appPath())->toBe('/home/acme/'.FakeForge::DOMAIN.'/current')
        ->and($lab->targetApp()->commit)->toBe($lab->sourceApp()->commit)
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([]);

    // The tool reaches the site's own user on both servers, and that is all it wrote on the old one.
    $keys = fn (string $server) => $forge->requests('POST', $server.'/ssh-keys')->pluck('body.user')->all();

    expect($keys($lab->sourceServerPath()))->toEqualCanonicalizing(['forge', 'acme'])
        ->and($keys($lab->targetServerPath()))->toEqualCanonicalizing(['forge', 'acme'])
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([])
        ->and($forge->writes($lab->sourceServerPath().'*')->reject(fn (array $request) => $request['path'] === $lab->sourceServerPath().'/ssh-keys')->all())->toBe([])
        ->and($lab->sourceState())->toBe($sourceBefore);

    expect(MigrationLab::changedEnvLines($lab->sourceSite()['env'], $site['env']))->toHaveKeys(['DB_USERNAME', 'DB_PASSWORD'])
        ->and(array_keys(MigrationLab::changedEnvLines($lab->sourceSite()['env'], $site['env'])))->each->toBeIn(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);
});

test('a second rehearsal reuses what the first one created', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    $lab->succeed(RunType::Rehearsal);

    $created = [
        'site' => $lab->targetSiteId(),
        'database' => $lab->migration->stateGet('target.database_id'),
        'database user' => $lab->migration->stateGet('target.database_user_id'),
        'password' => $lab->migration->stateGet('target.db.password'),
        'domains' => array_keys($lab->targetSite()['domains']),
        'redirect rules' => array_keys($lab->targetSite()['redirect_rules']),
        'certificates' => collect($lab->targetSite()['domains'])->map(fn (array $domain) => array_keys($domain['certificates']))->all(),
    ];
    $sourceBefore = $lab->sourceState();
    $bystandersBefore = $lab->bystanders();
    $second = $lab->timeline->mark();

    $lab->succeed(RunType::Rehearsal);

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($lab->migration->runs()->count())->toBe(2);

    // Nothing that exists already was asked for again…
    $creations = collect($forge->writes(null, $second))
        ->filter(fn (array $request) => $request['method'] === 'POST')
        ->map(fn (array $request) => $request['path'])
        ->reject(fn (string $path) => Str::endsWith($path, ['/deployments', '/integrations/laravel-maintenance']))
        ->values()->all();

    expect($creations)->toBe([]);

    // …and Forge holds exactly one of each.
    $site = $lab->targetSite();

    expect($forge->sitesOn(FakeForge::TARGET_SERVER)->where('name', FakeForge::DOMAIN)->pluck('id')->all())->toBe([$created['site']])
        ->and($forge->databasesOn(FakeForge::TARGET_SERVER)->where('name', FakeForge::DATABASE)->pluck('id')->all())->toBe([$created['database']])
        ->and($forge->databaseUsersOn(FakeForge::TARGET_SERVER)->where('name', FakeForge::DATABASE)->pluck('id')->all())->toBe([$created['database user']])
        ->and(array_keys($site['domains']))->toBe($created['domains'])
        ->and(collect($site['domains'])->pluck('name')->all())->toBe([FakeForge::DOMAIN, FakeForge::ALIAS])
        ->and(array_keys($site['redirect_rules']))->toBe($created['redirect rules'])
        ->and(collect($site['domains'])->map(fn (array $domain) => array_keys($domain['certificates']))->all())->toBe($created['certificates'])
        ->and($site['redirect_rules'])->toHaveCount(1)
        ->and(collect($site['domains'])->sum(fn (array $domain) => count($domain['certificates'])))->toBe(1);

    // The recorded ids and the database password are the same ones.
    expect($lab->targetSiteId())->toBe($created['site'])
        ->and($lab->migration->stateGet('target.database_id'))->toBe($created['database'])
        ->and($lab->migration->stateGet('target.database_user_id'))->toBe($created['database user'])
        ->and($lab->migration->stateGet('target.db.password'))->toBe($created['password'])
        ->and($site['env'])->toContain('DB_PASSWORD='.$created['password']."\n")
        ->and($lab->targetApp()->databaseError())->toBeNull();

    // The data was copied afresh, with the new site unable to serve meanwhile.
    expect($lab->servers->pipelines('pipeline.copy', $second))->toHaveCount(1)
        ->and($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE));

    $down = $lab->when($lab->forge('POST', $lab->targetSitePath().'/integrations/laravel-maintenance'), 'the new site put in maintenance mode again', $second);
    $copy = $lab->when($lab->pipeline('pipeline.copy'), 'the second copy', $second);

    expect($down)->toBeLessThan($copy)
        ->and($lab->targetApp()->down)->toBeFalse();

    // Still dormant, the old site still untouched.
    expect($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([])
        ->and($forge->writeLines($lab->sourceServerPath().'*', $second))->toBe([])
        ->and($lab->sourceState())->toBe($sourceBefore)
        ->and($lab->bystanders())->toBe($bystandersBefore);
});

/**
 * Things that go wrong once during a rehearsal. "The answer is lost" means
 * Forge did what was asked but the tool never saw the answer (a time-out):
 * retrying blindly would make the same thing twice.
 */
dataset('rehearsal faults', [
    'the deployment fails' => [
        fn (MigrationLab $lab) => $lab->forge->deploymentOutcomes = ['failed'],
        DeployTarget::class,
    ],
    'the answer to creating the database is lost' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('POST', '*/database/schemas', 504, ['message' => 'Gateway Timeout'], apply: true),
        CreateTargetDatabase::class,
    ],
    'the answer to creating the database user is lost' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('POST', '*/database/users', 504, ['message' => 'Gateway Timeout'], apply: true),
        CreateTargetDatabase::class,
    ],
    'the answer to creating the site is lost' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('POST', '*/servers/'.FakeForge::TARGET_SERVER.'/sites', 504, ['message' => 'Gateway Timeout'], apply: true),
        CreateTargetSite::class,
    ],
    'the answer to adding the alias domain is lost' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('POST', '*/domains', 504, ['message' => 'Gateway Timeout'], apply: true),
        AddAliasDomains::class,
    ],
    'the answer to creating the redirect rule is lost' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('POST', '*/redirect-rules', 504, ['message' => 'Gateway Timeout'], apply: true),
        CopySiteSettings::class,
    ],
    'writing the .env is refused' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('PUT', '*/environment', 500),
        WriteEnvironment::class,
    ],
    'the database copy breaks off half way' => [
        function (MigrationLab $lab) {
            $lab->servers->before('pipeline.copy', function () use ($lab) {
                // What a broken pipe leaves behind: some of the tables.
                if ($lab->servers->pipelines('pipeline.copy') === []) {
                    $lab->target->databases[FakeForge::DATABASE]['tables'] = array_slice($lab->source->tables(FakeForge::DATABASE), 0, 2, true);
                }
            });
            $lab->servers->failNext('pipeline.copy', 'mysqldump: Error 2013: Lost connection to MySQL server during query when dumping table `orders` at row: 20113', 2);
        },
        ImportTrialDatabase::class,
    ],
    'the answer to starting the deployment is lost' => [
        fn (MigrationLab $lab) => $lab->forge->failNext('POST', '*/deployments', 504, ['message' => 'Gateway Timeout'], apply: true),
        DeployTarget::class,
    ],
]);

test('a rehearsal that fails once carries on from the failed step without making anything twice', function (Closure $fault, string $failingStep) {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;
    $sourceBefore = $lab->sourceState();
    $bystandersBefore = $lab->bystanders();

    $fault($lab);

    $run = $lab->start(RunType::Rehearsal);

    $lab->assertRun($run, RunStatus::Failed);

    $failed = $run->steps()->where('status', StepStatus::Failed)->get();

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsing)
        ->and($failed->pluck('step')->all())->toBe([$failingStep])
        ->and($failed[0]->error)->not->toBeEmpty()
        ->and($run->steps()->where('position', '>', $failed[0]->position)->get()->map(fn ($step) => $step->status->value)->unique()->values()->all())->toBe(['pending'])
        // Even a half-built site is dormant, and the old one untouched.
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([]);

    $finished = $run->steps()->where('position', '<', $failed[0]->position)->get();
    $record = fn ($steps) => $steps->map(fn ($step) => [$step->step, $step->status, $step->started_at?->toIso8601String(), $step->finished_at?->toIso8601String(), $step->log])->all();
    $before = $record($finished);

    expect($finished->map(fn ($step) => $step->status->value)->unique()->diff(['done', 'skipped'])->all())->toBe([]);

    // Some time later someone presses Retry.
    $this->travel(20)->minutes();
    $resumed = $lab->timeline->mark();

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($lab->migration->runs()->count())->toBe(1)
        // Steps that had finished were left alone: same times, same log.
        ->and($record($run->steps()->where('position', '<', $failed[0]->position)->get()))->toBe($before);

    // Exactly one of everything.
    $site = $lab->targetSite();

    expect($forge->sitesOn(FakeForge::TARGET_SERVER)->pluck('name')->all())->toEqualCanonicalizing(['other.example.org', FakeForge::DOMAIN])
        ->and($forge->databasesOn(FakeForge::TARGET_SERVER)->pluck('name')->all())->toEqualCanonicalizing(['other_app', FakeForge::DATABASE.'_archive', FakeForge::DATABASE])
        ->and($forge->databaseUsersOn(FakeForge::TARGET_SERVER)->pluck('name')->all())->toEqualCanonicalizing(['other_app', FakeForge::DATABASE])
        ->and(collect($site['domains'])->pluck('name')->all())->toBe([FakeForge::DOMAIN, FakeForge::ALIAS])
        ->and(collect($site['redirect_rules'])->pluck('from')->all())->toBe(['/old-shop'])
        ->and(collect($site['domains'])->sum(fn (array $domain) => count($domain['certificates'])))->toBe(1)
        ->and($forge->activeCertificate($site['id'], FakeForge::DOMAIN))->not->toBeNull();

    // No request that creates one of those was sent a second time.
    foreach (['/database/schemas', '/database/users', '/sites', '/sites/*/domains', '/sites/*/redirect-rules', '/sites/*/domains/*/certificates'] as $path) {
        expect($forge->requests('POST', $lab->targetServerPath().$path)->count())->toBe(1, "POST {$path} was sent more than once.");
    }

    // The ids on record are the ones that exist.
    expect($lab->targetSiteId())->toBe($forge->siteNamed(FakeForge::TARGET_SERVER, FakeForge::DOMAIN)['id'])
        ->and($lab->migration->stateGet('target.database_id'))->toBe($forge->databasesOn(FakeForge::TARGET_SERVER)->firstWhere('name', FakeForge::DATABASE)['id'])
        ->and($lab->migration->stateGet('target.database_user_id'))->toBe($forge->databaseUsersOn(FakeForge::TARGET_SERVER)->firstWhere('name', FakeForge::DATABASE)['id']);

    // And the result is what an undisturbed rehearsal gives.
    expect($lab->target->tables(FakeForge::DATABASE))->toBe($lab->source->tables(FakeForge::DATABASE))
        ->and($lab->targetApp()->databaseError())->toBeNull()
        ->and($lab->targetApp()->commit)->toBe($lab->sourceApp()->commit)
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and(array_keys(MigrationLab::changedEnvLines($lab->sourceSite()['env'], $site['env'])))->each->toBeIn(['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'])
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($lab->timeline->where($lab->goLiveRequest()))->toBe([])
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([])
        ->and($forge->writeLines($lab->sourceServerPath().'*', $resumed))->toBe([])
        ->and($lab->sourceState())->toBe($sourceBefore)
        ->and($lab->bystanders())->toBe($bystandersBefore)
        ->and($lab->credentialFilesLeftOn($lab->source))->toBe([])
        ->and($lab->credentialFilesLeftOn($lab->target))->toBe([]);
})->with('rehearsal faults');

test('a site that clones with a deploy key pauses the rehearsal until the new key is in the repository', function () {
    $lab = $this->lab = MigrationLab::boot(['deploy_key' => true]);
    $forge = $lab->forge;
    $keygens = fn () => count(array_filter($lab->servers->local, fn (array $command) => $command['kind'] === 'keygen'));

    $run = $lab->start(RunType::Rehearsal);

    $lab->assertRun($run, RunStatus::Waiting);

    $step = $lab->step($run, CreateTargetSite::class);
    $key = $lab->migration->stateGet('target.deploy_key');

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsing)
        ->and($step->status)->toBe(StepStatus::Waiting)
        ->and($key['public'])->toStartWith('ssh-ed25519 ')
        ->and($key['public'])->not->toBe($lab->sourceSite()['deploy_key'])
        ->and($key['private'])->toContain('BEGIN OPENSSH PRIVATE KEY')
        // The person is shown the public key and can continue once it is added.
        ->and($step->error)->toStartWith('[ack] ')
        ->and($step->error)->toContain($key['public'])
        ->and($step->error)->toContain('git@github.com:acme/shop.git')
        ->and($step->error)->not->toContain(trim($key['private']))
        // Nothing was created while waiting.
        ->and($forge->requests('POST', $lab->targetServerPath().'/sites')->all())->toBe([])
        ->and($forge->sitesOn(FakeForge::TARGET_SERVER)->pluck('name')->all())->toBe(['other.example.org'])
        ->and($lab->migration->target_site_id)->toBeNull()
        ->and($run->steps()->where('position', '>', $step->position)->get()->map(fn ($later) => $later->status->value)->unique()->values()->all())->toBe(['pending'])
        ->and($keygens())->toBe(1);

    // Pressing Retry without confirming asks again, for the same key.
    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, CreateTargetSite::class)->error)->toBe($step->error)
        ->and($lab->migration->stateGet('target.deploy_key'))->toBe($key)
        ->and($forge->requests('POST', $lab->targetServerPath().'/sites')->all())->toBe([])
        ->and($keygens())->toBe(1);

    // "I have added it, continue."
    $run = $lab->resume($run, acknowledge: true);

    $lab->assertRun($run, RunStatus::Succeeded);

    $sites = $forge->requests('POST', $lab->targetServerPath().'/sites');

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($sites)->toHaveCount(1)
        ->and($sites[0]['body'])->toMatchArray([
            'name' => FakeForge::DOMAIN,
            'repository' => 'acme/shop',
            'public_deploy_key' => $key['public'],
            'private_deploy_key' => $key['private'],
            'push_to_deploy' => false,
        ])
        ->and($keygens())->toBe(1)
        ->and($lab->targetSite()['deploy_key'])->toBe($key['public'])
        ->and($lab->targetActivity())->toBe(MigrationLab::DORMANT)
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([]);

    // The private half is never shown: not in a step's log, not in an error.
    foreach ($run->steps()->get() as $logged) {
        expect((string) $logged->log.$logged->error)->not->toContain(trim($key['private']))
            ->and((string) $logged->log.$logged->error)->not->toContain(explode("\n", trim($key['private']))[1]);
    }

    // The key files made for ssh-keygen are gone.
    expect(glob(storage_path('app/private/migrator/tmp-*')))->toBe([]);
});

test('a database URL added to the old site after the review stops the rehearsal before the new site gets a .env or any data', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    // The review screen refuses a site with a database URL, but the .env is read again when a run starts.
    $forge->sites[FakeForge::SOURCE_SITE]['env'] .= "\nDB_URL=mysql://forge:secret@".FakeForge::SOURCE_IP."/acme_shop\n";

    $run = $lab->start(RunType::Rehearsal);

    $lab->assertRun($run, RunStatus::Failed);

    $step = $lab->step($run, WriteEnvironment::class);

    expect($step->status)->toBe(StepStatus::Failed)
        ->and($step->error)->toContain('DB_URL')
        // The new site never received the file, was never deployed and holds no data.
        ->and($forge->requests('PUT', $lab->targetSitePath().'/environment')->all())->toBe([])
        ->and($lab->targetSite()['env'])->not->toContain('DB_URL')
        ->and($lab->step($run, ImportTrialDatabase::class)->status)->toBe(StepStatus::Pending)
        ->and($lab->step($run, DeployTarget::class)->status)->toBe(StepStatus::Pending)
        ->and($forge->writeLines($forge->sourceSitePath().'*'))->toBe([]);
});

test('a site Forge lays out differently from the old one stops the rehearsal before anything is deployed to it', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    // As if Forge read the directory the tool sent in some other way than expected.
    $forge->createsSitesWithWebDirectory = '/public/public';

    $run = $lab->start(RunType::Rehearsal);

    $lab->assertRun($run, RunStatus::Failed);

    $step = $lab->step($run, CreateTargetSite::class);

    expect($step->status)->toBe(StepStatus::Failed)
        ->and($step->error)->toContain('/home/forge/'.FakeForge::DOMAIN.'/public/public')
        ->and($step->error)->toContain('"/home/forge/'.FakeForge::DOMAIN.'/public"')
        ->and($lab->step($run, WriteEnvironment::class)->status)->toBe(StepStatus::Pending)
        ->and($lab->step($run, ImportTrialDatabase::class)->status)->toBe(StepStatus::Pending)
        ->and($lab->step($run, DeployTarget::class)->status)->toBe(StepStatus::Pending);

    // Corrected in Forge by hand: the same run carries on.
    $forge->sites[$lab->targetSiteId()]['web_directory'] = '/public';

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    expect($forge->requests('POST', $lab->targetServerPath().'/sites'))->toHaveCount(1);
});

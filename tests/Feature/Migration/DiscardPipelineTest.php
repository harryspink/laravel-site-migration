<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\DeleteTargetResources;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

test('discarding after a rehearsal deletes exactly what the migration created on the new server', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $forge = $lab->forge;

    $site = $lab->targetSiteId();
    $database = $lab->migration->stateGet('target.database_id');
    $user = $lab->migration->stateGet('target.database_user_id');

    $sourceBefore = $lab->sourceState();
    $bystandersBefore = $lab->bystanders();
    $discarding = $lab->timeline->mark();

    expect($site)->toBe($forge->siteNamed(FakeForge::TARGET_SERVER, FakeForge::DOMAIN)['id'])
        ->and($database)->toBe($forge->databasesOn(FakeForge::TARGET_SERVER)->firstWhere('name', FakeForge::DATABASE)['id'])
        ->and($user)->toBe($forge->databaseUsersOn(FakeForge::TARGET_SERVER)->firstWhere('name', FakeForge::DATABASE)['id']);

    $run = $lab->succeed(RunType::Discard);

    expect($lab->migration->status)->toBe(MigrationStatus::Discarded)
        ->and($lab->step($run, DeleteTargetResources::class)->status)->toBe(StepStatus::Done);

    // Three deletions, by the ids on record, and no other change anywhere.
    expect($forge->writeLines(null, $discarding))->toEqualCanonicalizing([
        'DELETE '.$lab->targetServerPath().'/sites/'.$site,
        'DELETE '.$lab->targetServerPath().'/database/users/'.$user,
        'DELETE '.$lab->targetServerPath().'/database/schemas/'.$database,
    ]);

    // The site went first: it is what uses the database.
    $siteDeleted = $lab->when($lab->forge('DELETE', $lab->targetServerPath().'/sites/'.$site), 'the site deleted', $discarding);
    $databaseDeleted = $lab->when($lab->forge('DELETE', $lab->targetServerPath().'/database/schemas/'.$database), 'the database deleted', $discarding);

    expect($siteDeleted)->toBeLessThan($databaseDeleted);

    // They are gone, at Forge and on the server.
    expect($forge->sites)->not->toHaveKey($site)
        ->and($forge->databases)->not->toHaveKey($database)
        ->and($forge->databaseUsers)->not->toHaveKey($user)
        ->and($lab->target->site(FakeForge::DOMAIN))->toBeNull()
        ->and($lab->target->databases)->not->toHaveKey(FakeForge::DATABASE)
        ->and($lab->target->mysqlUsers)->not->toHaveKey(FakeForge::DATABASE);

    // What else lives on the new server is all still there.
    expect($forge->sitesOn(FakeForge::TARGET_SERVER)->pluck('id')->all())->toBe([FakeForge::OTHER_SITE])
        ->and($forge->databasesOn(FakeForge::TARGET_SERVER)->pluck('id')->all())->toEqualCanonicalizing([FakeForge::OTHER_DATABASE, FakeForge::ARCHIVE_DATABASE])
        ->and($forge->databaseUsersOn(FakeForge::TARGET_SERVER)->pluck('id')->all())->toBe([FakeForge::OTHER_DATABASE_USER])
        ->and($lab->bystanders())->toBe($bystandersBefore)
        ->and(array_keys($lab->target->databases))->toEqualCanonicalizing(['other_app', FakeForge::DATABASE.'_archive'])
        ->and(array_keys($lab->target->mysqlUsers))->toEqualCanonicalizing(['forge', 'other_app']);

    // The old site and server: not a single request that changes anything, no script run.
    expect($forge->writeLines($lab->sourceServerPath().'*', $discarding))->toBe([])
        ->and($forge->writeLines('/orgs/'.FakeForge::ORG.'/sites/*', $discarding))->toBe([])
        ->and($lab->source->scripts(null, $discarding))->toBe([])
        ->and($lab->sourceState())->toBe($sourceBefore)
        ->and($lab->sourceApp()->down)->toBeFalse();

    // The migration no longer points at anything.
    expect($lab->migration->target_site_id)->toBeNull()
        ->and($lab->migration->stateGet('target.site_id'))->toBeNull()
        ->and($lab->migration->stateGet('target.database_id'))->toBeNull()
        ->and($lab->migration->stateGet('target.database_user_id'))->toBeNull()
        ->and($lab->migration->stateGet('target.db'))->toBeNull()
        ->and($lab->migration->stateGet('intent'))->toBeNull();

    foreach ([RunType::Rehearsal, RunType::Final, RunType::Discard] as $type) {
        expect(fn () => $lab->start($type))->toThrow(DomainException::class);
    }
});

test('discarding leaves alone a database and site of the same name that the migration did not create', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    // The rehearsal stops before it creates anything: a database with that name is already there.
    $forge->databases[3999] = ['id' => 3999, 'server_id' => FakeForge::TARGET_SERVER, 'name' => FakeForge::DATABASE, 'status' => 'installed', 'created_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String()];
    $lab->target->databases[FakeForge::DATABASE] = ['tables' => ['somebody_elses' => ['rows' => 5, 'checksum' => '99']], 'views' => [], 'routines' => []];

    $run = $lab->start(RunType::Rehearsal);

    $lab->assertRun($run, RunStatus::Failed);

    expect($run->steps()->where('status', StepStatus::Failed)->first()->error)->toContain('already exists on the new server and was not created by this migration')
        ->and($forge->writeLines($lab->targetServerPath().'/database/*'))->toBe([])
        ->and($forge->writeLines($lab->targetServerPath().'/sites*'))->toBe([]);

    $discarding = $lab->timeline->mark();

    $lab->succeed(RunType::Discard);

    expect($lab->migration->status)->toBe(MigrationStatus::Discarded)
        ->and($forge->writeLines(null, $discarding))->toBe([])
        ->and($forge->databases)->toHaveKey(3999)
        ->and($lab->target->databases[FakeForge::DATABASE]['tables'])->toBe(['somebody_elses' => ['rows' => 5, 'checksum' => '99']])
        ->and($lab->target->sql())->toBe([]);
});

test('a site that has been cut over cannot be discarded', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $before = $lab->timeline->mark();
    $site = $lab->targetSiteId();

    expect(fn () => $lab->start(RunType::Discard))->toThrow(DomainException::class, 'cannot be discarded')
        ->and($lab->timeline->where(fn (array $event) => true, $before))->toBe([])
        ->and($lab->forge->sites)->toHaveKey($site)
        ->and($lab->target->databases)->toHaveKey(FakeForge::DATABASE)
        ->and($lab->migration->status)->toBe(MigrationStatus::CutOver);
});

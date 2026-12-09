<?php

use App\Enums\MigrationStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\CopyHealthcheck;
use App\Migration\Steps\DisarmSource;
use Illuminate\Support\Arr;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

test('completing with "disarm" turns the scheduler and Horizon off on the old site and leaves the rest of it alone', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $forge = $lab->forge;
    $source = $forge->sourceSitePath();

    $sourceBefore = $lab->sourceState();
    $liveBefore = $lab->targetActivity();
    $targetBefore = $lab->targetSite();
    $bystandersBefore = $lab->bystanders();
    $completing = $lab->timeline->mark();

    $run = $lab->succeed(RunType::Complete, ['disarm' => true]);

    expect($lab->migration->status)->toBe(MigrationStatus::Completed)
        ->and($lab->migration->completed_at)->not->toBeNull()
        ->and($lab->step($run, DisarmSource::class)->status)->toBe(StepStatus::Done)
        ->and($lab->step($run, CopyHealthcheck::class)->status)->toBe(StepStatus::Done);

    // The integrations that would start working again on a stray `artisan up` are off…
    expect($forge->writeLines($lab->sourceServerPath().'*', $completing))->toBe([
        'DELETE '.$source.'/integrations/laravel-scheduler',
        'DELETE '.$source.'/integrations/horizon',
    ])
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-scheduler'))->toBeFalse()
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'horizon'))->toBeFalse()
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'pulse'))->toBeFalse()
        ->and($forge->jobsOf(FakeForge::SOURCE_SITE)->all())->toBe([]);

    // …and the old site is otherwise what the cutover left: installed, down, with its data, .env and files.
    $after = $lab->sourceState();

    expect($lab->sourceApp()->down)->toBeTrue()
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-maintenance'))->toBeTrue()
        ->and($forge->sites)->toHaveKey(FakeForge::SOURCE_SITE)
        ->and(Arr::except($after['forge site'], ['integrations']))->toBe(Arr::except($sourceBefore['forge site'], ['integrations']))
        ->and(Arr::except($after['forge site']['integrations'], ['laravel-scheduler', 'horizon']))->toBe(Arr::except($sourceBefore['forge site']['integrations'], ['laravel-scheduler', 'horizon']))
        ->and(Arr::except($after, ['forge site', 'forge cron entries', 'forge processes']))->toBe(Arr::except($sourceBefore, ['forge site', 'forge cron entries', 'forge processes']))
        ->and($lab->source->scripts(null, $completing))->toBe([]);

    // The health check now watches the new site, at the same address.
    expect($forge->writeLines($lab->targetServerPath().'*', $completing))->toBe(['PUT '.$lab->targetSitePath().'/healthcheck'])
        ->and($forge->requests('PUT', $lab->targetSitePath().'/healthcheck')[0]['body'])->toBe(['healthcheck_endpoint' => 'https://'.FakeForge::DOMAIN.'/up'])
        ->and($lab->targetSite()['healthcheck'])->toBe('https://'.FakeForge::DOMAIN.'/up');

    // The new site keeps running exactly as it was.
    expect($lab->targetActivity())->toBe($liveBefore)
        ->and(Arr::except($lab->targetSite(), ['healthcheck']))->toBe(Arr::except($targetBefore, ['healthcheck']))
        ->and($lab->targetApp()->down)->toBeFalse()
        ->and($lab->target->scripts(null, $completing))->toBe([])
        ->and($lab->bystanders())->toBe($bystandersBefore);

    // A completed migration is closed: nothing more can be run on it but new certificates.
    foreach ([RunType::Rehearsal, RunType::Final, RunType::Abort, RunType::Rollback, RunType::Complete, RunType::Discard] as $type) {
        expect(fn () => $lab->start($type))->toThrow(DomainException::class);
    }
});

test('completing without "disarm" changes nothing at all on the old site', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $forge = $lab->forge;

    $sourceBefore = $lab->sourceState();
    $liveBefore = $lab->targetActivity();
    $completing = $lab->timeline->mark();

    $run = $lab->succeed(RunType::Complete, ['disarm' => false]);

    expect($lab->migration->status)->toBe(MigrationStatus::Completed)
        ->and($lab->migration->completed_at)->not->toBeNull()
        ->and($lab->step($run, DisarmSource::class)->status)->toBe(StepStatus::Skipped)
        ->and($lab->step($run, CopyHealthcheck::class)->status)->toBe(StepStatus::Done);

    expect($forge->writeLines($lab->sourceServerPath().'*', $completing))->toBe([])
        ->and($forge->requests(null, $lab->sourceServerPath().'*', $completing)->all())->toBe([])
        ->and($lab->sourceState())->toBe($sourceBefore)
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-scheduler'))->toBeTrue()
        ->and($forge->integrationEnabled(FakeForge::SOURCE_SITE, 'horizon'))->toBeTrue()
        ->and($lab->sourceApp()->down)->toBeTrue()
        ->and($lab->source->scripts(null, $completing))->toBe([]);

    expect($forge->writeLines(null, $completing))->toBe(['PUT '.$lab->targetSitePath().'/healthcheck'])
        ->and($lab->targetSite()['healthcheck'])->toBe('https://'.FakeForge::DOMAIN.'/up')
        ->and($lab->targetActivity())->toBe($liveBefore)
        ->and($lab->targetApp()->down)->toBeFalse();
});

test('completing is not offered before the site has been cut over', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    $before = $lab->timeline->mark();

    expect(fn () => $lab->start(RunType::Complete, ['disarm' => true]))->toThrow(DomainException::class)
        ->and($lab->timeline->where(fn (array $event) => true, $before))->toBe([])
        ->and($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($lab->forge->integrationEnabled(FakeForge::SOURCE_SITE, 'laravel-scheduler'))->toBeTrue();
});

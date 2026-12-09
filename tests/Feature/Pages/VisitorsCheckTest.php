<?php

use App\Models\User;
use Livewire\Livewire;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

// "Check where visitors go" on the page of a site that has been cut over, with the
// servers, Forge and DNS of the lab behind it.

beforeEach(function () {
    $this->lab = null;
    $this->actingAs(User::factory()->create());
});

afterEach(function () {
    $this->lab?->cleanUp();
});

it('finds out where visitors go when Cloudflare is in front, with a test file on the new server', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $cloudflare = ['188.114.97.5', '188.114.96.5'];

    // One name has had its origin changed in Cloudflare, the other has not. DNS shows the same for both.
    $lab->probe->putBehindProxy(FakeForge::DOMAIN, $cloudflare, FakeForge::TARGET_IP);
    $lab->probe->putBehindProxy(FakeForge::ALIAS, $cloudflare, FakeForge::SOURCE_IP);

    $started = $lab->timeline->mark();

    Livewire::test('pages::migrations.show', ['migration' => $lab->migration->refresh()])
        ->call('checkVisitors')
        ->assertSee('Cloudflare is in front of this site.')
        ->assertSee('and leave it proxied')
        ->assertSee('Cloudflare · 188.114.97.5, 188.114.96.5')
        ->assertSee('Visitors reach the new server')
        ->assertSee('A request for it reached the new server.')
        ->assertSee('Cloudflare does not send visitors to the new server yet')
        ->assertSee('A request for it answered 503, which is the old server\'s maintenance page.')
        ->assertDontSee('Points at the new server')
        ->assertDontSee('Still points at the old server');

    // One test file for both names, on the new server only, and removed again. Nothing changed in Forge.
    expect(array_column($lab->target->scripts(null, $started), 'kind'))->toBe(['app.publish', 'app.unpublish'])
        ->and($lab->source->scripts(null, $started))->toBe([])
        ->and($lab->targetApp()->published)->toBe([])
        ->and($lab->forge->writeLines(null, $started))->toBe([]);
});

it('says it could not tell, without failing, when the new server cannot be reached for the check', function () {
    $lab = $this->lab = MigrationLab::cutOver();

    $lab->probe->putBehindProxy(FakeForge::DOMAIN, ['198.51.100.7'], FakeForge::TARGET_IP);
    $lab->probe->pointDnsAt(FakeForge::ALIAS, [FakeForge::TARGET_IP]);
    $lab->servers->failNextScript('mkdir -p --', 'Permission denied');

    Livewire::test('pages::migrations.show', ['migration' => $lab->migration->refresh()])
        ->call('checkVisitors')
        ->assertSee('Something sits in front of this site')
        ->assertDontSee('Cloudflare is in front')
        ->assertSee('A proxy · 198.51.100.7')
        ->assertSee('Could not tell')
        ->assertSee('the test file could not be placed on the new server')
        ->assertSee('Points at the new server');
});

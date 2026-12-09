<?php

use App\Enums\MigrationStatus;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Enums\StepStatus;
use App\Migration\Steps\CloneCertificates;
use App\Migration\Steps\IssueCertificates;
use Tests\Support\FakeForge;
use Tests\Support\MigrationLab;

afterEach(function () {
    $this->lab?->cleanUp();
});

/** The certificates of the new site's domain with this name, by id. */
function targetCertificates(MigrationLab $lab, string $name): array
{
    return collect($lab->targetSite()['domains'])->firstWhere('name', $name)['certificates'];
}

function switchDns(MigrationLab $lab): void
{
    $lab->probe->pointDnsAt(FakeForge::DOMAIN, [FakeForge::TARGET_IP]);
    $lab->probe->pointDnsAt(FakeForge::ALIAS, [FakeForge::TARGET_IP]);
}

test('after the DNS switch the cloned certificate is replaced by a Let\'s Encrypt one that renews', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $forge = $lab->forge;
    $site = $lab->targetSiteId();
    $certificatesPath = $lab->targetSitePath().'/domains/*/certificates';

    // The rehearsal cloned the old site's certificate onto the new one and remembered which it is.
    $clone = $forge->activeCertificate($site, FakeForge::DOMAIN);
    $clones = $forge->requests('POST', $certificatesPath);

    expect($clones)->toHaveCount(1)
        ->and($clones[0]['body'])->toBe(['type' => 'clone', 'enable' => true, 'clone' => ['certificate_id' => FakeForge::CERTIFICATE]])
        ->and($clone)->not->toBeNull()
        ->and($lab->migration->stateGet('target.cloned_certificates'))->toBe([$clone['id']])
        ->and($lab->migration->stateGet('warnings.certificates'))->toBe([])
        ->and($forge->activeCertificate($site, FakeForge::ALIAS))->toBeNull();

    // ---- DNS still points at the old server: nothing can be issued yet -------
    $started = $lab->timeline->mark();

    $run = $lab->start(RunType::Certificates);

    $lab->assertRun($run, RunStatus::Waiting);

    $step = $lab->step($run, IssueCertificates::class);

    expect($step->status)->toBe(StepStatus::Waiting)
        // It says what to change, and can be told to go ahead regardless.
        ->and($step->error)->toStartWith('[ack] ')
        ->and($step->error)->toContain('- '.FakeForge::DOMAIN.' still resolves to the old server ('.FakeForge::SOURCE_IP.')')
        ->and($step->error)->toContain('- '.FakeForge::ALIAS.' still resolves to the old server')
        ->and($step->error)->toContain('Point the A record at '.FakeForge::TARGET_IP)
        ->and($step->error)->not->toContain('Cloudflare')
        // A name that points straight at a server needs no test file: nothing was run on either server.
        ->and($lab->target->scripts(null, $started))->toBe([])
        ->and($lab->probe->publicCalls)->toBe([])
        ->and($forge->writeLines(null, $started))->toBe([])
        ->and($forge->activeCertificate($site, FakeForge::DOMAIN)['id'])->toBe($clone['id']);

    // Only one of the two names has moved: still nothing is asked for.
    $lab->probe->pointDnsAt(FakeForge::DOMAIN, [FakeForge::TARGET_IP]);

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, IssueCertificates::class)->error)->toContain(FakeForge::ALIAS)
        ->and($lab->step($run, IssueCertificates::class)->error)->not->toContain('- '.FakeForge::DOMAIN)
        ->and($forge->writeLines(null, $started))->toBe([]);

    // ---- both names resolve to the new server ------------------------------
    switchDns($lab);

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    $issued = $forge->requests('POST', $certificatesPath, $started);
    $primary = $forge->activeCertificate($site, FakeForge::DOMAIN);
    $alias = $forge->activeCertificate($site, FakeForge::ALIAS);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver)
        // One request per name, each for a certificate Forge renews by itself.
        ->and($issued)->toHaveCount(2)
        ->and($issued->pluck('body')->unique()->values()->all())->toBe([
            ['type' => 'letsencrypt', 'letsencrypt' => ['verification_method' => 'http-01', 'key_type' => 'ecdsa']],
        ])
        // The clone is no longer what the site serves…
        ->and($primary['id'])->not->toBe($clone['id'])
        ->and($primary['type'])->toBe('letsencrypt')
        ->and(targetCertificates($lab, FakeForge::DOMAIN)[$clone['id']]['active'])->toBeFalse()
        // …and the alias, which had no certificate on the old server, has one too.
        ->and($alias['type'])->toBe('letsencrypt')
        // Nothing but the two certificates changed, and nothing at all on the old server.
        ->and($forge->writeLines(null, $started))->toHaveCount(2)
        ->and($forge->writeLines($lab->sourceServerPath().'*', $started))->toBe([])
        ->and($lab->source->scripts(null, $started))->toBe([])
        ->and($lab->target->scripts(null, $started))->toBe([]);

    // ---- running it again asks for nothing more ----------------------------
    $again = $lab->timeline->mark();

    $lab->succeed(RunType::Certificates);

    expect($forge->writeLines(null, $again))->toBe([])
        ->and($forge->activeCertificate($site, FakeForge::DOMAIN)['id'])->toBe($primary['id'])
        ->and($forge->activeCertificate($site, FakeForge::ALIAS)['id'])->toBe($alias['id']);
});

test('certificates are not offered before the site has been cut over', function () {
    $lab = $this->lab = MigrationLab::rehearsed();
    switchDns($lab);
    $before = $lab->timeline->mark();

    expect(fn () => $lab->start(RunType::Certificates))->toThrow(DomainException::class)
        ->and($lab->forge->writeLines(null, $before))->toBe([])
        ->and($lab->migration->status)->toBe(MigrationStatus::Rehearsed);
});

test('a certificate Forge refuses to clone does not stop the rehearsal, is reported, and is issued after the DNS switch', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;
    $forge->crossServerCertificateClone = false;

    $run = $lab->succeed(RunType::Rehearsal);

    $site = $lab->targetSiteId();
    $step = $lab->step($run, CloneCertificates::class);

    expect($lab->migration->status)->toBe(MigrationStatus::Rehearsed)
        ->and($step->status)->toBe(StepStatus::Done)
        ->and($step->log)->toContain('Could not clone the certificate for '.FakeForge::DOMAIN)
        ->and($lab->migration->stateGet('warnings.certificates'))->toBe([FakeForge::DOMAIN])
        ->and($lab->migration->stateGet('target.cloned_certificates'))->toBeNull()
        ->and($forge->activeCertificate($site, FakeForge::DOMAIN))->toBeNull()
        ->and($lab->targetApp()->tls)->toBeFalse();

    // The cutover goes through without HTTPS on the new server…
    $lab->succeed(RunType::Final);

    expect($lab->migration->status)->toBe(MigrationStatus::CutOver);

    // …and the certificate is issued once the name resolves there.
    switchDns($lab);
    $lab->succeed(RunType::Certificates);

    expect($forge->activeCertificate($site, FakeForge::DOMAIN)['type'])->toBe('letsencrypt')
        ->and($forge->activeCertificate($site, FakeForge::ALIAS)['type'])->toBe('letsencrypt')
        ->and($lab->targetApp()->tls)->toBeTrue();
});

test('a clone whose answer was lost is still known to be a clone, and is replaced after the DNS switch', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    // Forge clones the certificate, but its answer never arrives.
    $forge->failNext('POST', $forge->serverPath(FakeForge::TARGET_SERVER).'/sites/*/domains/*/certificates', 504, ['message' => 'Gateway Timeout'], apply: true);

    $lab->succeed(RunType::Rehearsal);

    $site = $lab->targetSiteId();
    $clone = $forge->activeCertificate($site, FakeForge::DOMAIN);

    // The certificate is there and serving. It is a copy of the old one, so it will never renew…
    expect($clone)->not->toBeNull()
        ->and($clone['type'])->toBe('letsencrypt')
        ->and($forge->requests('POST', $lab->targetSitePath().'/domains/*/certificates'))->toHaveCount(1)
        // …which the migration has to know, and it has nothing to warn about.
        ->and($lab->migration->stateGet('target.cloned_certificates'))->toBe([$clone['id']])
        ->and($lab->migration->stateGet('warnings.certificates'))->toBe([]);

    $lab->succeed(RunType::Final);
    switchDns($lab);
    $lab->succeed(RunType::Certificates);

    $active = $forge->activeCertificate($site, FakeForge::DOMAIN);

    expect($active['id'])->not->toBe($clone['id'])
        ->and(targetCertificates($lab, FakeForge::DOMAIN)[$clone['id']]['active'])->toBeFalse()
        ->and($forge->requests('POST', $lab->targetSitePath().'/domains/*/certificates')->where('body.type', 'letsencrypt'))->toHaveCount(2);
});

test('a clone request that fails at Forge and was not carried out is reported, not waited for forever', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    $forge->failNext('POST', $forge->serverPath(FakeForge::TARGET_SERVER).'/sites/*/domains/*/certificates', 500);

    $run = $lab->succeed(RunType::Rehearsal);

    $step = $lab->step($run, CloneCertificates::class);

    expect($step->status)->toBe(StepStatus::Done)
        ->and($step->log)->toContain('Could not clone the certificate for '.FakeForge::DOMAIN)
        ->and($lab->migration->stateGet('warnings.certificates'))->toBe([FakeForge::DOMAIN])
        ->and($lab->migration->stateGet('target.cloned_certificates'))->toBeNull()
        ->and($forge->activeCertificate($lab->targetSiteId(), FakeForge::DOMAIN))->toBeNull()
        // The request was made once; it is not repeated blindly.
        ->and($forge->requests('POST', $lab->targetSitePath().'/domains/*/certificates'))->toHaveCount(1);

    // A second rehearsal tries again, and this time the clone is made and remembered.
    $lab->succeed(RunType::Rehearsal);

    $clone = $forge->activeCertificate($lab->targetSiteId(), FakeForge::DOMAIN);

    expect($clone)->not->toBeNull()
        ->and($lab->migration->stateGet('target.cloned_certificates'))->toBe([$clone['id']])
        ->and($lab->migration->stateGet('warnings.certificates'))->toBe([]);
});

test('a clone that only turns up after the rehearsal gave up on it is still replaced after the DNS switch', function () {
    $lab = $this->lab = MigrationLab::boot();
    $forge = $lab->forge;

    // The rehearsal asks for the clone and gives up on it…
    $forge->crossServerCertificateClone = false;
    $lab->succeed(RunType::Rehearsal);

    $site = $lab->targetSiteId();

    expect($lab->migration->stateGet('intent.cloned_certificates'))->toContain(FakeForge::DOMAIN)
        ->and($lab->migration->stateGet('target.cloned_certificates'))->toBeNull();

    // …and then it becomes active after all. To Forge it is a Let's Encrypt certificate like any other.
    $late = $forge->certificateAppears($site, FakeForge::DOMAIN);

    // A second rehearsal finds it in place and has nothing to clone.
    $run = $lab->succeed(RunType::Rehearsal);

    expect($lab->step($run, CloneCertificates::class)->log)->toContain(FakeForge::DOMAIN.' already has an active certificate');

    $lab->succeed(RunType::Final);
    switchDns($lab);
    $run = $lab->succeed(RunType::Certificates);

    // It was asked for as a clone on this name, so it is not trusted to renew: a real one replaces it.
    $active = $forge->activeCertificate($site, FakeForge::DOMAIN);

    expect($active['id'])->not->toBe($late)
        ->and($active['type'])->toBe('letsencrypt')
        ->and($lab->migration->stateGet('target.issued_certificates'))->toContain($active['id'])
        ->and($lab->step($run, IssueCertificates::class)->log)->not->toContain(FakeForge::DOMAIN.' already has an active');

    // And once issued by the tool, it is left alone.
    $requests = $forge->requests('POST', $lab->targetSitePath().'/domains/*/certificates')->count();
    $run = $lab->succeed(RunType::Certificates);

    expect($forge->requests('POST', $lab->targetSitePath().'/domains/*/certificates'))->toHaveCount($requests)
        ->and($lab->step($run, IssueCertificates::class)->log)->toContain(FakeForge::DOMAIN.' already has an active Let\'s Encrypt certificate');
});

// ----- behind Cloudflare or another proxy ---------------------------------------

/** Addresses Cloudflare answers from, as a real proxied name resolves. */
const CLOUDFLARE = ['188.114.97.5', '188.114.96.5'];

test('behind Cloudflare, certificates wait until a request through the name reaches the new server, whatever DNS shows', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $forge = $lab->forge;
    $site = $lab->targetSiteId();

    // Both names are proxied. Cloudflare still passes requests on to the old server.
    $lab->probe->putBehindProxy(FakeForge::DOMAIN, CLOUDFLARE, FakeForge::SOURCE_IP);
    $lab->probe->putBehindProxy(FakeForge::ALIAS, CLOUDFLARE, FakeForge::SOURCE_IP);

    $started = $lab->timeline->mark();
    $run = $lab->start(RunType::Certificates);

    $lab->assertRun($run, RunStatus::Waiting);

    $step = $lab->step($run, IssueCertificates::class);

    expect($step->error)->toStartWith('[ack] ')
        ->and($step->error)->toContain('- '.FakeForge::DOMAIN.' is behind Cloudflare (188.114.97.5, 188.114.96.5). A request for it answered 503, which is the old server\'s maintenance page.')
        ->and($step->error)->toContain('set the A record to '.FakeForge::TARGET_IP.' and leave it proxied')
        ->and($step->error)->not->toContain('wait for the old record to expire')
        ->and($forge->writeLines(null, $started))->toBe([])
        // The test file went to the new server only, was asked for over plain HTTP first, and is gone again.
        ->and(array_column($lab->target->scripts(null, $started), 'kind'))->toBe(['app.publish', 'app.unpublish'])
        ->and($lab->source->scripts(null, $started))->toBe([])
        ->and($lab->targetApp()->published)->toBe([])
        ->and($lab->probe->publicCalls[0]['url'])->toStartWith('http://'.FakeForge::DOMAIN.'/.well-known/forge-migrator/')
        ->and($lab->probe->publicCalls[0]['status'])->toBe(503);

    // The A record is changed in Cloudflare for one name. Public DNS looks exactly as before.
    $lab->probe->putBehindProxy(FakeForge::DOMAIN, CLOUDFLARE, FakeForge::TARGET_IP);

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, IssueCertificates::class)->error)->toContain('- '.FakeForge::ALIAS.' is behind Cloudflare')
        ->and($lab->step($run, IssueCertificates::class)->error)->not->toContain('- '.FakeForge::DOMAIN)
        ->and($forge->writeLines(null, $started))->toBe([]);

    // And for the other.
    $lab->probe->putBehindProxy(FakeForge::ALIAS, CLOUDFLARE, FakeForge::TARGET_IP);

    $run = $lab->resume($run);

    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->step($run, IssueCertificates::class)->log)->toContain(FakeForge::DOMAIN.' resolves to Cloudflare (188.114.97.5, 188.114.96.5), and a request for it reached the new server.')
        ->and($forge->activeCertificate($site, FakeForge::DOMAIN)['type'])->toBe('letsencrypt')
        ->and($forge->activeCertificate($site, FakeForge::ALIAS)['type'])->toBe('letsencrypt')
        ->and($lab->targetApp()->published)->toBe([])
        ->and($lab->source->scripts(null, $started))->toBe([]);
});

test('a proxy that refuses the check cannot be told apart, and the person can say the switch is done', function () {
    $lab = $this->lab = MigrationLab::cutOver();
    $forge = $lab->forge;

    // The origin has been changed, but a firewall rule at the proxy turns the tool's request away.
    foreach ([FakeForge::DOMAIN, FakeForge::ALIAS] as $name) {
        $lab->probe->putBehindProxy($name, CLOUDFLARE, FakeForge::TARGET_IP);
        $lab->probe->refusals[$name] = 403;
    }

    $started = $lab->timeline->mark();
    $run = $lab->start(RunType::Certificates);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, IssueCertificates::class)->error)->toStartWith('[ack] ')
        ->and($lab->step($run, IssueCertificates::class)->error)->toContain('was refused with 403 before it reached either server, so this could not be checked')
        ->and($forge->writeLines(null, $started))->toBe([]);

    // "Continue": no more checking, the certificates are asked for.
    $run = $lab->resume($run, acknowledge: true);

    $lab->assertRun($run, RunStatus::Succeeded);

    expect($lab->step($run, IssueCertificates::class)->log)->toContain('by choice')
        ->and($forge->writeLines(null, $started))->toHaveCount(2)
        ->and($forge->activeCertificate($lab->targetSiteId(), FakeForge::DOMAIN)['type'])->toBe('letsencrypt')
        ->and($lab->targetApp()->published)->toBe([]);
});

test('a proxy that is not Cloudflare is described as one, with what to change there', function () {
    $lab = $this->lab = MigrationLab::cutOver();

    $lab->probe->putBehindProxy(FakeForge::DOMAIN, ['198.51.100.7'], FakeForge::SOURCE_IP);
    $lab->probe->pointDnsAt(FakeForge::ALIAS, [FakeForge::TARGET_IP]);

    $run = $lab->start(RunType::Certificates);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, IssueCertificates::class)->error)
        ->toContain('- '.FakeForge::DOMAIN.' resolves to 198.51.100.7, which is neither server, so something sits in front of it.')
        ->toContain('(its origin) to '.FakeForge::TARGET_IP)
        ->not->toContain('Cloudflare\'s DNS settings')
        ->not->toContain('- '.FakeForge::ALIAS);
});

test('names waiting for different reasons each get their line, and the same advice is given once', function () {
    $lab = $this->lab = MigrationLab::cutOver();

    // One name was never switched, the other lost its record altogether.
    $lab->probe->pointDnsAt(FakeForge::ALIAS, []);

    $run = $lab->start(RunType::Certificates);

    $lab->assertRun($run, RunStatus::Waiting);

    $error = $lab->step($run, IssueCertificates::class)->error;

    expect($error)->toContain('- '.FakeForge::DOMAIN.' still resolves to the old server')
        ->and($error)->toContain('- '.FakeForge::ALIAS.' has no A record.')
        ->and(substr_count($error, 'Point the A record at '.FakeForge::TARGET_IP))->toBe(1);
});

test('when the test file cannot be placed the step says so and still offers to continue', function () {
    $lab = $this->lab = MigrationLab::cutOver();

    $lab->probe->putBehindProxy(FakeForge::DOMAIN, CLOUDFLARE, FakeForge::TARGET_IP);
    $lab->probe->pointDnsAt(FakeForge::ALIAS, [FakeForge::TARGET_IP]);
    $lab->servers->failNextScript('mkdir -p --', 'Permission denied');

    $run = $lab->start(RunType::Certificates);

    $lab->assertRun($run, RunStatus::Waiting);

    expect($lab->step($run, IssueCertificates::class)->error)->toStartWith('[ack] ')
        ->and($lab->step($run, IssueCertificates::class)->error)->toContain('the test file could not be placed on the new server')
        ->and($lab->probe->publicCalls)->toBe([]);

    // The next try works.
    $lab->assertRun($lab->resume($run), RunStatus::Succeeded);
});

<?php

namespace App\Migration\Steps;

use App\Forge\ForgeException;
use App\Migration\MigrationContext;
use App\Migration\Step;
use Throwable;

/**
 * Copies the old site's certificates so HTTPS works on the new server
 * before DNS moves. Cloned certificates do not renew: Let's Encrypt
 * certificates replace them after the DNS switch.
 */
class CloneCertificates extends Step
{
    public function label(): string
    {
        return 'Clone SSL certificates from the old site';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return array_filter((array) $c->snap('certificates', [])) === [] ? 'the old site has no active certificate.' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        $sourceDomains = collect($c->snap('domains', []))->keyBy('id');
        $targetDomains = collect($c->forge->domains($server, $site))->keyBy('name');
        $failures = [];

        foreach ((array) $c->snap('certificates', []) as $sourceDomainId => $certificate) {
            $name = $sourceDomains[$sourceDomainId]['name'] ?? null;
            $target = $name ? $targetDomains->get($name) : null;

            if (! $certificate || ! $target) {
                continue;
            }

            if ($c->forge->activeCertificate($server, $site, (int) $target['id'])) {
                $c->log("{$name} already has an active certificate.");

                continue;
            }

            // Recorded before asking: whatever certificate turns up on this name afterwards
            // is then known to be a possible clone, which does not renew, even if Forge's
            // answer is lost or the clone only becomes active after this step gave up.
            $c->put('intent.cloned_certificates', array_values(array_unique([
                ...(array) $c->state('intent.cloned_certificates', []),
                $name,
            ])));

            // A certificate that cannot be cloned is not worth failing the rehearsal for:
            // it is reported, and can be dealt with in Forge before cutover.
            try {
                try {
                    $c->forge->createCertificate($server, $site, (int) $target['id'], [
                        'type' => 'clone',
                        'enable' => true,
                        'clone' => ['certificate_id' => (int) $certificate['id']],
                    ]);
                } catch (ForgeException $e) {
                    // A refusal is final. Anything else may be a request Forge carried out
                    // while its answer was lost: the clone is then waited for all the same,
                    // so that it is remembered as one and not later taken for a certificate
                    // that renews.
                    if ($e->status >= 400 && $e->status < 500) {
                        throw $e;
                    }

                    $c->log("Forge did not confirm the clone for {$name} ({$e->getMessage()}). Checking whether it was made anyway.");
                }

                $active = $c->wait(
                    fn () => $c->forge->activeCertificate($server, $site, (int) $target['id']),
                    'resource',
                    "the certificate for {$name} to be installed",
                );

                // Remembered so the clone is later replaced by a certificate that renews.
                $c->put('target.cloned_certificates', array_values(array_unique([
                    ...(array) $c->state('target.cloned_certificates', []),
                    (int) $active['id'],
                ])));

                $c->log("Certificate for {$name} cloned and active.");
            } catch (Throwable $e) {
                $failures[] = $name;
                $c->log("Could not clone the certificate for {$name}: ".$e->getMessage());
            }
        }

        $c->put('warnings.certificates', $failures);

        if ($failures !== []) {
            $c->log('HTTPS will not work on the new server for: '.implode(', ', $failures).'. Install a certificate for these in Forge before cutover, or accept a short HTTPS gap after the DNS switch.');
        }
    }
}

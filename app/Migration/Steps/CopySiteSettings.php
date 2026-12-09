<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;

class CopySiteSettings extends Step
{
    public function label(): string
    {
        return 'Copy Composer and npm credentials and redirect rules';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        $anything = $c->snap('composer_credentials') || $c->snap('npm_credentials') || $c->snap('redirect_rules');

        return $anything ? null : 'the site has none of these.';
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        $existing = collect($c->forge->siteList($server, $site, 'composer/credentials'))->pluck('repository')->all();
        foreach ($c->snap('composer_credentials', []) as $credential) {
            $c->redactor->add($credential['password'] ?? null);

            if (! in_array($credential['repository'], $existing, true)) {
                $c->forge->siteCreate($server, $site, 'composer/credentials', [
                    'repository' => $credential['repository'],
                    'username' => $credential['username'],
                    'password' => $credential['password'],
                ]);
                $c->log("Composer credentials for {$credential['repository']} copied.");
            }
        }

        $existing = collect($c->forge->siteList($server, $site, 'npm/credentials'))->pluck('registry')->all();
        foreach ($c->snap('npm_credentials', []) as $credential) {
            $c->redactor->add($credential['token'] ?? null);

            if (! in_array($credential['registry'], $existing, true)) {
                $c->forge->siteCreate($server, $site, 'npm/credentials', array_filter([
                    'registry' => $credential['registry'],
                    'token' => $credential['token'],
                    'scopes' => $credential['scopes'] ?? null,
                ]));
                $c->log("npm credentials for {$credential['registry']} copied.");
            }
        }

        $existing = collect($c->forge->siteList($server, $site, 'redirect-rules'))
            ->map(fn (array $rule) => $rule['from'].'|'.$rule['to'].'|'.$rule['type'])->all();
        foreach ($c->snap('redirect_rules', []) as $rule) {
            if (! in_array($rule['from'].'|'.$rule['to'].'|'.$rule['type'], $existing, true)) {
                $c->forge->siteCreate($server, $site, 'redirect-rules', [
                    'from' => $rule['from'],
                    'to' => $rule['to'],
                    'type' => $rule['type'],
                ]);
                $c->log("Redirect {$rule['from']} → {$rule['to']} copied.");
            }
        }
    }
}

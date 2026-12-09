<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\SshKeyInstaller;
use App\Migration\Step;

class InstallTargetSiteUserKey extends Step
{
    public function __construct(private readonly SshKeyInstaller $installer) {}

    public function label(): string
    {
        return 'Install the SSH key for the site\'s isolated user on the new server';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        return $c->targetPaths()->user === 'forge' ? 'the site is not isolated; it runs as forge.' : null;
    }

    public function handle(MigrationContext $c): void
    {
        $user = $c->targetPaths()->user;

        $this->installer->ensure($c->targetServer(), $user);
        $c->log("SSH works to the new server as {$user}.");
    }
}

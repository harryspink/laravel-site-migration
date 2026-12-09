<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\SshKeyInstaller;
use App\Migration\Step;

class InstallSshKeys extends Step
{
    public function __construct(private readonly SshKeyInstaller $installer) {}

    public function label(): string
    {
        return 'Install the tool\'s SSH key on both servers';
    }

    public function handle(MigrationContext $c): void
    {
        $this->installer->ensure($c->sourceServer());
        $c->log('SSH works to the old server as forge.');

        $this->installer->ensure($c->targetServer());
        $c->log('SSH works to the new server as forge.');

        // Commands in the site directory run as the site's own user.
        $siteUser = $c->sourcePaths()->user;

        if ($siteUser !== 'forge') {
            $this->installer->ensure($c->sourceServer(), $siteUser);
            $c->log("SSH works to the old server as {$siteUser} (the site's isolated user).");
        }
    }
}

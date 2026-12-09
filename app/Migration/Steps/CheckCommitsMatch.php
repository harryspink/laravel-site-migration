<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\Step;

/**
 * A deploy always takes the branch tip. If the old site is behind the tip,
 * cutting over would also release code that has never run in production.
 */
class CheckCommitsMatch extends Step
{
    public function label(): string
    {
        return 'Check both sites run the same commit';
    }

    public function handle(MigrationContext $c): void
    {
        $source = $c->sourceApp()->currentCommit() ?? $c->snap('latest_deployment.commit.hash');
        $target = $c->targetApp()->currentCommit() ?? $c->state('target.deployed_commit');

        if (! $source || ! $target) {
            $c->log('Could not read the deployed commit on both sides; not compared.');

            return;
        }

        if ($source === $target) {
            $c->log('Both sites are on '.substr($source, 0, 10).'.');

            return;
        }

        if ($c->acknowledged()) {
            $c->log('Different commits accepted: old '.substr($source, 0, 10).', new '.substr($target, 0, 10).'.');

            return;
        }

        throw new NeedsAttention(
            'The old site runs commit '.substr($source, 0, 10).' and the new site runs '.substr($target, 0, 10)
            .'. Cutting over now would also release that newer code, and run its migrations, for the first time. Deploy the old site and check again, or continue anyway.',
            acknowledgeable: true,
        );
    }
}

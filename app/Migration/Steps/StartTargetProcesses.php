<?php

namespace App\Migration\Steps;

use App\Forge\ForgeException;
use App\Migration\Dormancy;
use App\Migration\ForgeOps;
use App\Migration\Guards\SourceIsDown;
use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\Step;
use Illuminate\Support\Str;

/** Go-live begins: from this step on the new site does real work, and Abort gives way to Roll back. */
class StartTargetProcesses extends Step
{
    public function label(): string
    {
        return 'Go live: start background processes, Horizon and Pulse on the new site';
    }

    public function guards(): array
    {
        return [SourceIsDown::class];
    }

    public function handle(MigrationContext $c): void
    {
        $server = $c->targetServerId();
        $site = $c->targetSiteId();

        $c->put('golive.started', true);

        $serving = collect(Dormancy::SERVING)
            ->map(fn (string $name) => $c->forge->integration($server, $site, $name)['process_id'])->filter()->all();

        $existing = collect($c->forge->backgroundProcesses($server, $site))
            ->reject(fn (array $process) => in_array($process['id'], $serving, true));

        $refused = [];

        foreach ($c->snap('background_processes', []) as $process) {
            if ($existing->contains(fn (array $current) => $current['command'] === $process['command'] && ($current['directory'] ?? null) === ($process['directory'] ?? null))) {
                $c->log("Already running: {$process['command']}");

                continue;
            }

            $settings = $this->supervisorSettings($c, (int) $process['id']);

            try {
                $c->forge->createBackgroundProcess($server, array_filter([
                    'name' => Str::limit((string) $process['command'], 80, ''),
                    'site_id' => $site,
                    'command' => $process['command'],
                    'user' => $process['user'] ?? 'forge',
                    'directory' => $process['directory'] ?? null,
                    'processes' => max(1, (int) ($process['processes'] ?? 1)),
                    'startsecs' => $settings['startsecs'] ?? null,
                    'stopwaitsecs' => $settings['stopwaitsecs'] ?? null,
                    'stopsignal' => $settings['stopsignal'] ?? null,
                ], fn ($value) => $value !== null));
            } catch (ForgeException $e) {
                if (! $e->isValidation()) {
                    throw $e;
                }

                // Forge will not take this definition (its API description allows only root
                // and forge as the user, which rules out an isolated site's own user).
                // The old site is down: carry on with everything else, then ask.
                $refused[] = ['process' => $process, 'reason' => $e->getMessage()];

                continue;
            }

            $c->log("Started: {$process['command']}".($settings === []
                ? ' — its stop-wait and start settings could not be read from the old server and are Forge\'s defaults; review them in Forge.'
                : ''));
        }

        foreach (['horizon', 'pulse'] as $name) {
            if ($c->snap("integrations.{$name}.enabled")) {
                ForgeOps::setIntegration($c, $server, $site, $name, true);
                $c->log(ucfirst($name).' enabled.');
            }
        }

        if ($refused === []) {
            return;
        }

        $list = collect($refused)->map(fn (array $item) => sprintf(
            '  %s   (user %s, directory %s, %d process(es))',
            $item['process']['command'],
            $item['process']['user'] ?? 'forge',
            $item['process']['directory'] ?? 'none',
            max(1, (int) ($item['process']['processes'] ?? 1)),
        ))->implode("\n");

        if ($c->acknowledged()) {
            $c->put('warnings.processes', array_column(array_column($refused, 'process'), 'command'));
            $c->log("Not started, left for you to create in Forge:\n{$list}");

            return;
        }

        throw new NeedsAttention(
            'Forge would not create '.count($refused)." background process(es) through its API ({$refused[0]['reason']}).\n\n"
            ."Create them by hand on the new site in Forge now, then press Check again. Or press Continue to go on without them.\n\n{$list}",
            acknowledgeable: true,
        );
    }

    /**
     * Forge's API does not return these; they are in the Supervisor config on the old server.
     *
     * @return array{startsecs?: int, stopwaitsecs?: int, stopsignal?: string}
     */
    private function supervisorSettings(MigrationContext $c, int $processId): array
    {
        $result = $c->sourceSsh()->tryRun('cat /etc/supervisor/conf.d/daemon-'.$processId.'.conf 2>/dev/null');

        if ($result->failed() || $result->trimmed() === '') {
            return [];
        }

        $settings = [];

        foreach (['startsecs' => 'int', 'stopwaitsecs' => 'int', 'stopsignal' => 'string'] as $key => $type) {
            if (preg_match('/^'.$key.'\s*=\s*(\S+)/m', $result->output, $m)) {
                $settings[$key] = $type === 'int' ? (int) $m[1] : 'SIG'.preg_replace('/^SIG/', '', strtoupper($m[1]));
            }
        }

        return $settings;
    }
}

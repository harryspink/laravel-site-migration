<?php

namespace App\Migration\Steps;

use App\Migration\EnvEditor;
use App\Migration\MigrationContext;
use App\Migration\SnapshotBuilder;
use App\Migration\Step;
use App\Migration\TargetPlan;
use RuntimeException;

/** Re-reads the old site so anything changed since it was last read is carried over. */
class RefreshSnapshot extends Step
{
    public function __construct(private readonly SnapshotBuilder $builder) {}

    public function label(): string
    {
        return 'Re-read the old site from Forge';
    }

    public function handle(MigrationContext $c): void
    {
        $old = $c->migration->snapshot ?? [];
        $new = $this->builder->build($c->sourceServerId(), $c->sourceSiteId());

        $before = TargetPlan::sourceDatabase((string) ($old['env'] ?? ''));
        $after = TargetPlan::sourceDatabase((string) ($new['env'] ?? ''));

        if ($before['database'] !== $after['database'] || $before['username'] !== $after['username']) {
            throw new RuntimeException('The old site now points at a different database than it did when this migration was set up. Discard this migration and start a new one.');
        }

        foreach (['isolated', 'zero_downtime_deployments', 'user', 'name'] as $fixed) {
            if (($old['site'][$fixed] ?? null) !== ($new['site'][$fixed] ?? null)) {
                throw new RuntimeException("The old site's \"{$fixed}\" setting changed since this migration was set up; that can only be set when a site is created. Discard this migration and start a new one.");
            }
        }

        $changes = [];

        if ($keys = EnvEditor::changedKeys((string) ($old['env'] ?? ''), (string) ($new['env'] ?? ''))) {
            $changes[] = '.env keys: '.implode(', ', $keys);
        }

        if (trim((string) ($old['deployment_script']['content'] ?? '')) !== trim((string) ($new['deployment_script']['content'] ?? ''))) {
            $changes[] = 'deployment script';
        }

        foreach (['scheduled_jobs' => 'cron entries', 'background_processes' => 'background processes', 'webhooks' => 'deployment webhooks'] as $key => $label) {
            if (self::signature($old[$key] ?? []) !== self::signature($new[$key] ?? [])) {
                $changes[] = $label;
            }
        }

        foreach ($new['integrations'] ?? [] as $name => $integration) {
            if (($old['integrations'][$name]['enabled'] ?? false) !== ($integration['enabled'] ?? false)) {
                $changes[] = $name.' '.($integration['enabled'] ? 'enabled' : 'disabled');
            }
        }

        $c->migration->update(['snapshot' => $new]);
        $c->redactor->addFromEnv($new['env'] ?? null);

        $c->log($changes === []
            ? 'Nothing changed on the old site since it was last read.'
            : 'Changed since it was last read, and carried over: '.implode('; ', $changes).'.');
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private static function signature(array $items): array
    {
        $signature = array_map(
            fn (array $item) => implode('|', [$item['command'] ?? '', $item['user'] ?? '', $item['frequency'] ?? '', $item['cron'] ?? '', $item['processes'] ?? '', $item['url'] ?? '']),
            $items,
        );

        sort($signature);

        return $signature;
    }
}

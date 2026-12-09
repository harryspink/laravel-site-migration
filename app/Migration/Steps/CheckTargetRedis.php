<?php

namespace App\Migration\Steps;

use App\Migration\MigrationContext;
use App\Migration\Step;
use App\Ssh\RemoteRedis;
use RuntimeException;

/**
 * If another site on the new server already uses this application's Redis
 * key prefix, their caches and queues would mix: its Horizon could run
 * this site's jobs. Checked before the site exists there.
 */
class CheckTargetRedis extends Step
{
    public function label(): string
    {
        return 'Check Redis on the new server for a clashing key prefix';
    }

    public function skipReason(MigrationContext $c): ?string
    {
        if ($c->hasTargetSite()) {
            return 'the site already exists on the new server; this was checked before it was created.';
        }

        $drivers = [
            $c->state('source.app.cache.driver'),
            $c->state('source.app.queue.driver'),
            $c->state('source.app.session.driver'),
        ];

        return in_array('redis', $drivers, true) ? null : 'the application does not use Redis.';
    }

    public function handle(MigrationContext $c): void
    {
        if ($elsewhere = RemoteRedis::remoteHosts((array) $c->state('source.app', []))) {
            $c->forget('target.redis_clear');
            $c->log('The application\'s Redis is not on its own server ('.implode(', ', $elsewhere).'). The new site will use the same one; it is left alone.');

            return;
        }

        $prefix = (string) $c->state('source.app.redis.prefix', '');

        if ($prefix === '') {
            $c->log('The application has no Redis key prefix, so its keys cannot be told apart from other sites\'. Redis on the new server will not be purged at cutover.');

            return;
        }

        $databases = collect($c->state('source.app.redis.connections', []))->pluck('database')->unique()->values()->all() ?: [0];
        $pattern = escapeshellarg(RemoteRedis::escapeGlob($prefix).'*');

        $script = collect($databases)
            ->map(fn (int $database) => "redis-cli -n {$database} --scan --pattern {$pattern} 2>&1 | sed -n '1,3p'")
            ->implode("\n");

        $found = $c->targetSsh()->tryRun($script."\ntrue", 60);

        if (preg_match('/NOAUTH|WRONGPASS|Could not connect|command not found/i', $found->output.$found->errorOutput)) {
            $c->log('Could not inspect Redis on the new server ('.trim($found->output.$found->errorOutput).'). Redis will not be purged at cutover.');

            return;
        }

        if ($found->trimmed() !== '') {
            throw new RuntimeException(
                "Redis on the new server already holds keys starting with \"{$prefix}\" — another site there uses the same prefix. Give one of them a different REDIS_PREFIX (or APP_NAME) before migrating. Examples: ".implode(', ', $found->lines())
            );
        }

        $c->put('target.redis_clear', true);
        $c->log("No keys starting with \"{$prefix}\" on the new server.");
    }
}

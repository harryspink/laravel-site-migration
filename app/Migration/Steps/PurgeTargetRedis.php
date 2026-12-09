<?php

namespace App\Migration\Steps;

use App\Migration\EnvEditor;
use App\Migration\Guards\TargetNotLive;
use App\Migration\MigrationContext;
use App\Migration\NeedsAttention;
use App\Migration\Step;
use App\Ssh\RemoteRedis;
use App\Ssh\SshException;

/**
 * Browsing the rehearsal site fills its cache from the trial data and can
 * queue jobs. Both must go before the site goes live on the final data.
 * Only this application's keys are removed — `cache:clear` would run
 * FLUSHDB and empty every other site's cache in the same Redis.
 */
class PurgeTargetRedis extends Step
{
    public function __construct(private readonly RemoteRedis $redis) {}

    public function label(): string
    {
        return 'Clear the new site\'s own cache and queues in Redis';
    }

    public function guards(): array
    {
        return [TargetNotLive::class];
    }

    public function skipReason(MigrationContext $c): ?string
    {
        if ($elsewhere = RemoteRedis::remoteHosts((array) $c->state('source.app', []))) {
            return 'the application\'s Redis is not on the new server ('.implode(', ', $elsewhere).'): the old site uses the same one, so nothing is removed from it.';
        }

        $drivers = [$c->state('source.app.cache.driver'), $c->state('source.app.queue.driver'), $c->state('source.app.session.driver')];

        if (! in_array('redis', $drivers, true)) {
            return 'the application does not use Redis.';
        }

        return $c->state('target.redis_clear')
            ? null
            : 'the application\'s Redis keys could not be told apart from other sites\' at rehearsal. If the rehearsal site was used, clear its cache by hand after cutover.';
    }

    public function handle(MigrationContext $c): void
    {
        $app = $c->targetApp()->inspect();
        $prefix = (string) ($app['redis']['prefix'] ?? '');

        if ($prefix === '' || $prefix !== (string) $c->state('source.app.redis.prefix')) {
            $c->log('The new site\'s Redis prefix is not the one checked at rehearsal; nothing was removed.');

            return;
        }

        $connections = collect($app['redis']['connections'] ?? []);

        // The .env is copied as it is, so a Redis that is not on the new server itself is
        // the very one the old site uses. Its keys under this prefix are the live
        // application's delayed jobs, cache and sessions, not leftovers of the rehearsal.
        $elsewhere = RemoteRedis::remoteHosts($app);

        if ($elsewhere !== []) {
            $c->log('The application\'s Redis is not on the new server ('.implode(', ', $elsewhere).'), so the old site uses the same one. Nothing was removed from it.');

            return;
        }

        $targets = $connections->pluck('database')->unique()
            ->map(fn (int $database) => ['database' => $database, 'prefix' => $prefix])->values()->all();

        $env = EnvEditor::make((string) $c->snap('env', ''));
        $first = $connections->first() ?? [];

        if ($c->acknowledged()) {
            $c->put('warnings.redis', true);
            $c->log('Redis on the new server was not cleared, by choice. Clear the new site\'s cache by hand after cutover.');

            return;
        }

        try {
            $removed = $this->redis->purge($c->targetSsh(), $targets, [
                'host' => $first['host'] ?? '127.0.0.1',
                'port' => $first['port'] ?? 6379,
                'password' => $env->get('REDIS_PASSWORD'),
            ]);
        } catch (SshException $e) {
            // Leftovers of the rehearsal are a nuisance, not a reason to keep the old site down.
            throw new NeedsAttention(
                "The new site's leftover cache and queues in Redis could not be cleared: {$e->getMessage()}\n\n"
                .'Check again to retry. Or continue without clearing: the new site may then serve cache entries from the rehearsal until you clear its cache by hand.',
                acknowledgeable: true,
            );
        }

        $c->log("Removed {$removed} key(s) starting with \"{$prefix}\".");
    }
}

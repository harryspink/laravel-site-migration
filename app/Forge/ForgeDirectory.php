<?php

namespace App\Forge;

use Illuminate\Support\Facades\Cache;

/**
 * Server and site lists for the pages, cached briefly so that browsing the
 * wizard does not eat into Forge's 60-requests-a-minute allowance.
 */
class ForgeDirectory
{
    private const TTL = 300;

    public function __construct(private readonly ForgeClient $forge) {}

    /** @return array<int, array<string, mixed>> */
    public function servers(): array
    {
        return Cache::remember($this->key('servers'), self::TTL, fn () => collect($this->forge->servers())
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all());
    }

    /** @return array<string, mixed>|null */
    public function server(int $id): ?array
    {
        return collect($this->servers())->firstWhere('id', $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function sites(int $serverId): array
    {
        return Cache::remember($this->key('sites.'.$serverId), self::TTL, fn () => collect($this->forge->sites($serverId))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all());
    }

    public function forget(?int $serverId = null): void
    {
        Cache::forget($this->key('servers'));

        if ($serverId) {
            Cache::forget($this->key('sites.'.$serverId));
        }
    }

    private function key(string $name): string
    {
        return 'forge-directory:'.$this->forge->organization().':'.$name;
    }
}

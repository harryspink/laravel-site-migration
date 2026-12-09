<?php

namespace Tests\Support;

/**
 * One ordered record of everything the fakes saw: Forge requests, SSH
 * scripts, local pipelines and HTTP probes. Tests use it to assert that
 * effects happened in a particular order across those channels.
 */
class Timeline
{
    /** @var array<int, array<string, mixed>> */
    public array $events = [];

    /**
     * @param  array<string, mixed>  $event
     * @return int the event's position
     */
    public function add(string $channel, array $event): int
    {
        $seq = count($this->events);

        $this->events[] = ['seq' => $seq, 'channel' => $channel] + $event;

        return $seq;
    }

    /** Update an event after the fact (its outcome is only known once handled). */
    public function amend(int $seq, array $values): void
    {
        $this->events[$seq] = $values + $this->events[$seq];
    }

    /** A position to compare later events against. */
    public function mark(): int
    {
        return count($this->events);
    }

    /**
     * @param  callable(array<string, mixed>): bool  $filter
     * @return array<int, array<string, mixed>>
     */
    public function where(callable $filter, int $from = 0): array
    {
        return array_values(array_filter(
            array_slice($this->events, $from),
            $filter,
        ));
    }

    /** Position of the first matching event at or after $from, or null. */
    public function first(callable $filter, int $from = 0): ?int
    {
        return $this->where($filter, $from)[0]['seq'] ?? null;
    }

    /** Position of the last matching event, or null. */
    public function last(callable $filter, int $from = 0): ?int
    {
        $matches = $this->where($filter, $from);

        return $matches === [] ? null : $matches[count($matches) - 1]['seq'];
    }
}

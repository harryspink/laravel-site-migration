<?php

namespace Tests\Support;

/**
 * A Redis server that is not on either of the two servers: a managed
 * Redis, or one machine's Redis that several application servers use.
 * Give the same instance to every FakeServer that can reach it.
 */
class FakeRedis
{
    /** @param  array<int, array<int, string>>  $databases  database number => keys */
    public function __construct(public array $databases = []) {}
}

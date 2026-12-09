<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/*
 * Nothing in the migrator's tests may reach Forge, a server or the clock:
 * a request or process that is not faked fails the test, and waiting is instant.
 */
$isolate = function () {
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    Sleep::fake(syncWithCarbon: true);
    RateLimiter::clear('forge-api');
};

pest()->extend(TestCase::class)
    ->beforeEach($isolate)
    ->in('Unit');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach($isolate)
    ->in('Feature/Migration', 'Feature/Forge', 'Feature/Ssh', 'Feature/Pages', 'Feature/Console');

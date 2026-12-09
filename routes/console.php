<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Fails runs whose worker died, and re-checks that cut-over sites' old copies are still down.
Schedule::command('migrator:watch')->everyFiveMinutes()->withoutOverlapping();

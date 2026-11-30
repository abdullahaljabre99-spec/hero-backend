<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Punch-receipt pipeline: dispatch due/pending jobs, back-fill missing ones, flag stuck ones.
Schedule::command('attendance:print-sweep')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('attendance:sync-devices')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
// Persist a potential-absence result for the previous company-local day after
// its shifts have ended. Missing punches remain reviewable, never final absences.
Schedule::command('attendance:calculate-missing-days')->hourly()->withoutOverlapping()->onOneServer();

// HR reminders: probation ending, contract expiry, document expiry (per-company warning windows).
Schedule::command('lifecycle:send-expiry-reminders')->dailyAt('06:00')->withoutOverlapping()->onOneServer();

// F-07: purge personal access tokens that expired more than a day ago.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();

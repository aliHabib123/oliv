<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

Schedule::command('checkout:expire-sessions')->everyFiveMinutes()->withoutOverlapping(15)->onOneServer();
// Card 8.10: scheduled portal pushes.
Schedule::command('push:send-scheduled')->everyMinute()->withoutOverlapping(10)->onOneServer();
// Card 8.12: how each store signs shoppers in.
Schedule::command('commerce:check-sign-in')->dailyAt('03:00')->withoutOverlapping(60)->onOneServer();
// Card 9.1: the countries and currencies each store sells in.
Schedule::command('commerce:check-markets')->dailyAt('03:15')->withoutOverlapping(60)->onOneServer();
// Card 10.5: apps stuck in the same state for more than a week (once per platform per state).
Schedule::command('apps:check-stuck')->dailyAt('07:00')->withoutOverlapping(60)->onOneServer();

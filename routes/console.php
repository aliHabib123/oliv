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

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A shared host has no worker: cron runs schedule:run every minute.
Schedule::command('report-exports:prune')->daily();

// Each store sets its own closing time, so this checks often; a run with nothing to close is a few light queries.
Schedule::command('daily-closings:auto-close')->everyFiveMinutes()->withoutOverlapping();

// The net under serving customer orders as goods come in: picks up what that missed (see CustomerOrderArrivalService).
Schedule::command('orders:set-aside')->hourly()->withoutOverlapping();

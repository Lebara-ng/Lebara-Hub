<?php

use Illuminate\Support\Facades\Schedule;

// Warn the IT lead when an open ticket passes its escalation point (run `php artisan schedule:work` or a cron)
Schedule::command('sabihub:sla-check')->everyFiveMinutes()->withoutOverlapping();

// Send waiting emails every minute (the same cron line runs this; no separate worker is needed)
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(5);

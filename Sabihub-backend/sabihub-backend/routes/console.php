<?php

use Illuminate\Support\Facades\Schedule;

// Warn the IT lead when an open ticket passes its escalation point (run `php artisan schedule:work` or a cron)
Schedule::command('sabihub:sla-check')->everyFiveMinutes()->withoutOverlapping();

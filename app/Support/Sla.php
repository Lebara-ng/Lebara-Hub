<?php

namespace App\Support;

use App\Models\Ticket;
use Carbon\CarbonImmutable;

/** IT SLA clock: counts support hours only (Mon–Fri, 08:00–18:00 WAT) unless the priority runs 24/7. */
class Sla
{
    public static function terms(string $priority): array
    {
        $all = config('sabihub.sla');
        return $all[$priority] ?? $all['Medium'];
    }

    public static function minutes(\DateTimeInterface $a, \DateTimeInterface $b, bool $allDay): float
    {
        $a = CarbonImmutable::instance($a); $b = CarbonImmutable::instance($b);
        if ($b <= $a) return 0;
        if ($allDay) return $a->diffInSeconds($b) / 60;
        ['start' => $s, 'end' => $e] = config('sabihub.support_hours');
        $t = $a; $m = 0.0;
        for ($guard = 0; $t < $b && $guard < 4000; $guard++) {
            if ($t->isWeekend() || $t->hour >= $e) { $t = $t->addDay()->setTime($s, 0); continue; }
            if ($t->hour < $s) { $t = $t->setTime($s, 0); continue; }
            $close = $t->setTime($e, 0);
            $stop = $b < $close ? $b : $close;
            $m += $t->diffInSeconds($stop) / 60;
            $t = $close;
        }
        return $m;
    }

    /** SLA-clock minutes used so far, net of time paused while waiting on the requester / supplier */
    public static function used(Ticket $k, ?\DateTimeInterface $now = null): float
    {
        $t = self::terms($k->priority);
        $now = $k->status === 'done' ? ($k->closed_at ?? now()) : ($now ?? now());
        $paused = $k->paused_minutes + ($k->status === 'wait' && $k->pause_started_at ? self::minutes($k->pause_started_at, $now, $t['all_day']) : 0);
        return max(0, self::minutes($k->created_at, $now, $t['all_day']) - $paused);
    }

    public static function needsEscalation(Ticket $k): bool
    {
        if (in_array($k->status, ['done', 'esc', 'wait'], true)) return false;
        return self::used($k) >= self::terms($k->priority)['esc'];
    }
}

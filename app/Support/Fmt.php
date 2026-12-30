<?php

namespace App\Support;

/** Display helpers so the page shows exactly what it showed before */
class Fmt
{
    public static function naira(float $n): string { return '₦'.number_format($n, fmod(round($n, 2), 1) == 0 ? 0 : 2); }
    public static function day($d): string { return $d ? $d->format('j M Y') : ''; }
    public static function short($d): string { return $d ? $d->format('j M') : ''; }
    public static function hm($d): string { return $d ? $d->format('H:i') : '—'; }
    public static function dur($a, $b): string
    {
        $m = max(0, (int) round(($b->getTimestamp() - $a->getTimestamp()) / 60));
        return intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
    }
    public static function ms($d): ?int { return $d ? $d->getTimestamp() * 1000 : null; }

    /** Working days between two dates, weekends excluded (public holidays are checked by HR) */
    public static function workingDays($a, $b): int
    {
        $n = 0;
        for ($d = $a->copy(); $d <= $b; $d = $d->addDay()) {
            if (! $d->isWeekend()) $n++;
        }
        return $n;
    }
}

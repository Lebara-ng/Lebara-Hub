<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Setting;
use App\Models\Trip;
use App\Models\User;
use App\Support\Access;
use App\Support\Notify;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Clock in / out. Clock-in works only on the office network (the server compares the request's public IP
 * with the office addresses IT registers), except on the person's weekly work-from-home day or an official trip, both set by HR.
 */
class AttendanceController extends Controller
{
    public const WD = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    private static function officeList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) Setting::getValue('office_ips', ''))), fn ($x) => $x !== '' && ! str_starts_with($x, '[')));
    }

    public static function onOffice(?string $ip): bool
    {
        if (! $ip) return false;
        foreach (self::officeList() as $p) {
            if (str_ends_with($p, '*') ? str_starts_with($ip, substr($p, 0, -1)) : $ip === $p) return true;
        }
        return false;
    }

    /** Trip or weekly WFH day covering a date, or null */
    public static function remoteOn(User $u, Carbon $day): ?string
    {
        if (Trip::where('user_id', $u->id)->whereDate('from_date', '<=', $day)->whereDate('to_date', '>=', $day)->exists()) return 'Trip';
        if ($u->wfh_day && (! $u->wfh_from || $u->wfh_from->lte($day)) && $day->dayOfWeek === (int) $u->wfh_day) return 'WFH';
        return null;
    }

    public function network(Request $r)
    {
        return response()->json(['st' => self::onOffice($r->ip()) ? 'office' : 'off', 'ip' => $r->ip()]);
    }

    public function clockIn(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'forms') && ! Access::isPartner($me), 403);
        $today = now()->startOfDay();
        abort_if(Attendance::where('user_id', $me->id)->whereDate('date', $today)->exists(), 422, 'You have already clocked in today.');
        $mode = self::remoteOn($me, $today) ?? (self::onOffice($r->ip()) ? 'Office' : null);
        abort_unless($mode, 403, 'Clock-in blocked · connect to the office network');
        [$h, $m] = array_map('intval', explode(':', (string) Setting::getValue('work_start', '09:00')) + [0, 0]);
        $now = now();
        $a = Attendance::create(['user_id' => $me->id, 'date' => $today, 'clock_in' => $now, 'mode' => $mode,
            'late' => $now->gt($today->copy()->setTime($h, $m)), 'ip' => $r->ip()]);
        return response()->json(['ok' => true, 'mode' => $mode, 'late' => $a->late, 'at' => $now->format('H:i')]);
    }

    public function clockOut(Request $r)
    {
        $a = Attendance::where('user_id', $r->user()->id)->whereDate('date', now()->startOfDay())->first();
        abort_unless($a, 422, 'You have not clocked in today.');
        abort_if($a->clock_out, 422, 'You have already clocked out today.');
        $a->update(['clock_out' => now()]);
        return response()->json(['ok' => true, 'at' => now()->format('H:i')]);
    }

    // ----- HR: weekly WFH day, official trips, office network, work start -----
    private function hr(Request $r): User
    {
        abort_unless(Access::canManageAttendance($r->user()), 403, 'Only HR sets work-from-home days and trips.');
        return $r->user();
    }

    public function setWfh(Request $r)
    {
        $me = $this->hr($r);
        $d = $r->validate(['user_id' => ['required', 'exists:users,id'], 'day' => ['required', 'integer', 'between:1,5'], 'from' => ['required', 'date']]);
        $u = User::find($d['user_id']);
        $u->forceFill(['wfh_day' => $d['day'], 'wfh_from' => $d['from']])->save();
        Notify::user($u, 'HR set your work-from-home day: '.self::WD[$d['day']], 'Every week from '.Carbon::parse($d['from'])->format('j M'), '#/attendance', 'info', $me);
        return response()->json(['ok' => true]);
    }

    public function clearWfh(Request $r, User $user)
    {
        $this->hr($r);
        $user->forceFill(['wfh_day' => null, 'wfh_from' => null])->save();
        return response()->json(['ok' => true]);
    }

    public function addTrip(Request $r)
    {
        $me = $this->hr($r);
        $d = $r->validate(['user_id' => ['required', 'exists:users,id'], 'from' => ['required', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'note' => ['nullable', 'string', 'max:200']], ['to.after_or_equal' => 'The last day must be on or after the first day.']);
        $t = Trip::create(['user_id' => $d['user_id'], 'from_date' => $d['from'], 'to_date' => $d['to'] ?? $d['from'], 'note' => $d['note'] ?? null, 'set_by' => $me->id]);
        Notify::user(User::find($d['user_id']), 'HR marked an official trip on your calendar', $t->from_date->format('j M').($t->to_date->ne($t->from_date) ? ' – '.$t->to_date->format('j M') : ''), '#/attendance', 'info', $me);
        return response()->json(['ok' => true, 'id' => $t->id]);
    }

    public function removeTrip(Request $r, Trip $trip)
    {
        $this->hr($r);
        $trip->delete();
        return response()->json(['ok' => true]);
    }

    public function officeNetwork(Request $r)
    {
        $this->hr($r);
        $ips = $r->validate(['ips' => ['nullable', 'string', 'max:1000']])['ips'] ?? '';
        foreach (preg_split('/[\s,;]+/', $ips) as $p) {
            $p = trim($p);
            abort_if($p !== '' && ! preg_match('/^[0-9a-f.:]+\*?$/i', $p), 422, "“{$p}” is not an internet address.");
        }
        Setting::putValue('office_ips', $ips);
        return response()->json(['ok' => true]);
    }

    public function workStart(Request $r)
    {
        $this->hr($r);
        Setting::putValue('work_start', $r->validate(['time' => ['required', 'date_format:H:i']])['time']);
        return response()->json(['ok' => true]);
    }
}

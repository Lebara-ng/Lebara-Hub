<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\Access;
use App\Support\Fmt;
use App\Support\Notify;
use App\Support\Recipients;
use App\Support\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Leave: line manager → COO → HR records it. */
class LeaveController extends Controller
{
    public const TYPES = ['Annual leave', 'Sick leave', 'Maternity / paternity', 'Compassionate', 'Study leave', 'Unpaid leave'];

    public function store(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'forms') && ! Access::isPartner($me), 403);
        $d = $r->validate(['type' => ['required', Rule::in(self::TYPES)], 'start' => ['required', 'date'], 'end' => ['required', 'date', 'after_or_equal:start'],
            'reason' => ['required', 'string', 'max:2000'], 'to' => ['nullable', 'array', 'max:50']], ['end.after_or_equal' => 'End date must be on or after the start date.']);
        $a = Carbon::parse($d['start']); $b = Carbon::parse($d['end']);
        $days = Fmt::workingDays($a, $b);
        abort_if($days < 1, 422, 'Those dates are all weekend days.');

        $to = Recipients::pick('mgr', $r->input('to'), (int) $me->id);
        $leave = LeaveRequest::create(['sent_to' => $to, 'user_id' => $me->id, 'type' => $d['type'], 'start_date' => $a, 'end_date' => $b, 'days' => $days,
            'reason' => $d['reason'], 'stage' => 1, 'status' => Workflow::LEAVE_STATUS[1]]);
        Notify::users(Recipients::users($to), 'Leave request waiting for your approval', $me->name.' · '.$d['type'], '#/leave', 'approve', $me);
        return response()->json(['ok' => true, 'id' => $leave->id, 'days' => $days]);
    }

    public function decide(Request $r, LeaveRequest $leave)
    {
        $me = $r->user();
        $leave->load('user.departments');
        abort_unless(Workflow::leaveCanAct($me, $leave), 403, 'This request isn’t waiting for you.');
        $d = $r->validate(['approve' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:500']]);
        $stage = (int) $leave->stage;
        $leave->approvals()->create(['stage' => $stage, 'user_id' => $me->id, 'action' => $d['approve'] ? 'approved' : 'rejected', 'comment' => $d['comment'] ?? null]);
        $summary = $leave->user->name.' · '.$leave->type.' · '.Fmt::short($leave->start_date).' – '.Fmt::day($leave->end_date);

        if (! $d['approve']) {
            $leave->update(['rejected_stage' => $stage, 'status' => 'Rejected']);
            Notify::user($leave->user, 'Your leave request was rejected', $summary, '#/leave', 'result', $me, array_filter(['Rejected by' => $me->name, 'Reason' => $d['comment'] ?? null]));
            return response()->json(['ok' => true, 'message' => 'Rejected · the employee is notified']);
        }

        $next = $stage + 1;
        if ($next === 2 && ($me->role === 'coo' || $leave->user->role === 'coo')) $next = 3;   // the COO doesn't approve twice, or their own
        $leave->update(['stage' => $next, 'status' => Workflow::LEAVE_STATUS[$next]]);
        if ($next === 2) Notify::users(Notify::role('coo'), 'Leave request waiting for COO approval', $summary, '#/leave', 'approve', $me);
        if ($next === 3) Notify::users(Notify::dept('hr'), 'Approved leave to record', $summary, '#/leave', 'hr', $me);
        if ($next === 4) Notify::user($leave->user, 'Your leave is approved and recorded', $summary, '#/leave', 'result', $me);
        return response()->json(['ok' => true, 'message' => [2 => 'Approved · sent to the COO', 3 => 'Approved · sent to HR to record', 4 => 'Recorded · leave balance updated'][$next]]);
    }
}

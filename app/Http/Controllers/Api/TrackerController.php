<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrackerSubmission;
use App\Models\User;
use App\Support\Access;
use App\Support\Notify;
use App\Support\Workflow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Daily tracker: staff submit → line manager approves or returns with a note. HR is not involved. */
class TrackerController extends Controller
{
    public const CATS = ['Sales & activation', 'Customer', 'Report / analysis', 'Meeting', 'Admin', 'Marketing', 'Other'];
    public const ST = ['Done', 'In progress', 'Not started', 'Blocked'];

    public function store(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'forms') && ! Access::isPartner($me), 403);
        $d = $r->validate([
            'dept' => ['nullable', 'string', 'max:120'],
            'rows' => ['required', 'array', 'min:1', 'max:40'],
            'rows.*.task' => ['required', 'string', 'max:300'],
            'rows.*.cat' => ['required', Rule::in(self::CATS)],
            'rows.*.st' => ['required', Rule::in(self::ST)],
            'rows.*.res' => ['nullable', 'string', 'max:300'],
            'rows.*.hrs' => ['nullable', 'numeric', 'between:0,24'],
            'next' => ['nullable', 'string', 'max:2000'],
            'blk' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'max:'.config('sabihub.max_upload_kb')],
        ], ['rows.required' => 'Add at least one task before you submit.']);
        $today = now()->startOfDay();
        $open = TrackerSubmission::where('user_id', $me->id)->whereDate('date', $today)->first();
        abort_if($open && $open->mgr_status === 'Approved', 422, 'Today’s tracker is already approved.');
        if ($open) $open->delete();   // resubmitting after "Edit" or a return replaces today's entry

        $rows = array_map(fn ($x) => ['task' => trim($x['task']), 'cat' => $x['cat'], 'st' => $x['st'], 'res' => trim((string) ($x['res'] ?? '')), 'hrs' => (string) ($x['hrs'] ?? '')], $d['rows']);
        $s = TrackerSubmission::create(['user_id' => $me->id, 'date' => $today, 'department_name' => $d['dept'] ?? optional($me->departments->first())->name,
            'rows' => $rows, 'next_plan' => $d['next'] ?? null, 'blockers' => $d['blk'] ?? null, 'mgr_status' => 'Pending']);
        if ($file = $r->file('file')) $s->update(['file_path' => $file->store('tracker/'.$s->id, config('sabihub.files_disk')), 'file_name' => mb_substr($file->getClientOriginalName(), 0, 190)]);

        $hrs = array_sum(array_map(fn ($x) => (float) $x['hrs'], $rows));
        $blocked = array_values(array_filter($rows, fn ($x) => $x['st'] === 'Blocked'));
        $mgr = Access::lineManager($me);
        Notify::user($mgr, "Daily tracker waiting for your approval · {$me->name}", count($rows).' task'.(count($rows) === 1 ? '' : 's')." · {$hrs} h".($blocked ? ' · '.count($blocked).' blocked' : ''), '#/tracker/approve', 'approve', $me);
        if ($blocked || ! empty($d['blk'])) Notify::user($mgr, 'Support needed on a daily tracker', mb_substr($blocked[0]['task'] ?? $d['blk'], 0, 60), '#/tracker/approve', 'approve', $me);
        $me->forceFill(['preferences' => array_merge((array) $me->preferences, ['sheet' => null])])->save();
        return response()->json(['ok' => true, 'id' => $s->id]);
    }

    /** "Edit" today's submission: withdraws it so it can be changed and sent again */
    public function withdraw(Request $r, TrackerSubmission $submission)
    {
        abort_unless($submission->user_id === $r->user()->id, 404);
        abort_if($submission->mgr_status === 'Approved', 422, 'An approved tracker can’t be changed.');
        $submission->delete();
        return response()->json(['ok' => true]);
    }

    public function decide(Request $r, TrackerSubmission $submission)
    {
        $me = $r->user();
        $submission->load('user.departments');
        abort_unless(Workflow::trackerCanDecide($me, $submission), 403, 'Only the line manager can approve this tracker.');
        $d = $r->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:1000']]);
        abort_if(! $d['approve'] && trim((string) ($d['note'] ?? '')) === '', 422, 'Add a note so the employee knows what to fix.');
        $submission->update(['mgr_status' => $d['approve'] ? 'Approved' : 'Returned', 'mgr_note' => $d['note'] ?? null, 'mgr_by' => $me->id, 'mgr_at' => now()]);
        Notify::user($submission->user, $d['approve'] ? 'Your line manager approved your daily tracker' : 'Your line manager returned your daily tracker',
            $d['approve'] ? $submission->date->format('D d M') : mb_substr($d['note'], 0, 60), '#/tracker', 'info', $me);
        return response()->json(['ok' => true]);
    }

    public function comment(Request $r, TrackerSubmission $submission)
    {
        $me = $r->user();
        $submission->load('user');
        abort_unless($submission->user_id === $me->id || Workflow::trackerCanDecide($me, $submission), 403);
        $body = $r->validate(['text' => ['required', 'string', 'max:1000']])['text'];
        $submission->comments()->create(['user_id' => $me->id, 'body' => $body]);
        if ($submission->user_id !== $me->id) Notify::user($submission->user, 'New comment on your daily tracker', mb_substr($body, 0, 60), '#/tracker', 'info', $me);
        return response()->json(['ok' => true]);
    }

    /** Remind the manager's team members who haven't submitted today */
    public function remind(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::isMgr($me), 403);
        $done = TrackerSubmission::whereDate('date', now()->startOfDay())->pluck('user_id')->all();
        $team = User::with('departments')->where('status', 'Active')->where('role', '!=', 'partner')->where('id', '!=', $me->id)->whereNotIn('id', $done)->get()
            ->filter(fn ($u) => in_array($me->role, ['ceo', 'coo'], true) || Access::isLineManagerOf($me, $u));
        Notify::users($team, 'Reminder: submit your daily tracker', now()->format('D d M'), '#/tracker', 'info', $me);
        return response()->json(['ok' => true, 'count' => $team->count()]);
    }
}

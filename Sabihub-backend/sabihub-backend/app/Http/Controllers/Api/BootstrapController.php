<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Department;
use App\Models\DocumentLink;
use App\Models\EquipmentRequest;
use App\Models\Event;
use App\Models\ExpenseClaim;
use App\Models\FinanceEnquiry;
use App\Models\Guide;
use App\Models\HubNotification;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryRequest;
use App\Models\LeaveRequest;
use App\Models\MonthTag;
use App\Models\NewsPost;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TrackerSubmission;
use App\Models\Trip;
use App\Models\User;
use App\Support\Access;
use App\Support\Fmt;
use App\Support\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Everything the signed-in person is allowed to see, shaped exactly like the page's own data,
 * so every screen works unchanged. The page reloads this after each action.
 */
class BootstrapController extends Controller
{
    private const TONES = ['pink' => ['var(--pink-soft)', 'var(--pink-ink)'], 'sky' => ['var(--sky)', 'var(--blue)'], 'neutral' => ['var(--neutral)', 'var(--ink)']];

    public function show(Request $request)
    {
        $me = $request->user()->load('departments');
        $isAdmin = Access::isAdmin($me);
        $partner = Access::isPartner($me);
        $depts = Department::orderBy('position')->get()->keyBy('id');
        $users = User::with('departments')->orderBy('name')->get();
        $today = now()->startOfDay();

        $out = [
            'user' => ['id' => $me->id, 'email' => $me->email, 'name' => $me->name, 'title' => $me->job_title, 'initials' => $me->initials(), 'photo' => $me->photoUrl()],
            'role' => $me->role,
            'myDept' => Access::primaryDept($me) ?? 'cpbi',
            'memberOf' => Access::memberOf($me),
            'partnerId' => $me->employee_id ?: 'P-'.$me->id,
            'partnerAccess' => [],
            'me' => ['phone' => $me->phone ?? '', 'loc' => $me->location ?? ''],
            'settings' => array_merge(['appr' => true, 'ann' => true, 'digest' => false, 'start' => '#/home'], (array) $me->pref('settings', [])),
            'train' => array_values((array) $me->pref('train', [0, 0, 0])),
            'sheetDraft' => $me->pref('sheet'),
            'workStart' => Setting::getValue('work_start', '09:00'),
            'officeIPs' => Access::canManageAttendance($me) ? (string) Setting::getValue('office_ips', '') : '',
            'itAgents' => array_values((array) Setting::getValue('it_agents', ['[IT Lead]', '[IT Support Officer 1]', '[IT Support Officer 2]'])),
        ];

        // ---------- partner access ----------
        if ($partner) {
            $out['partnerAccess'][$out['partnerId']] = ['depts' => Access::memberOf($me), 'feat' => (array) (($me->partner_access ?? [])['feat'] ?? [])];
        } elseif ($isAdmin) {
            foreach ($users->where('role', 'partner') as $p) {
                $out['partnerAccess'][$p->employee_id ?: 'P-'.$p->id] = ['depts' => array_values((array) (($p->partner_access ?? [])['depts'] ?? [])), 'feat' => (array) (($p->partner_access ?? [])['feat'] ?? [])];
            }
        }

        // ---------- people ----------
        $deptNames = fn (User $u) => $u->role === 'partner'
            ? implode(' · ', array_map(fn ($k) => optional($depts->firstWhere('key', $k))->name ?? $k, (array) (($u->partner_access ?? [])['depts'] ?? [])))
            : ($u->departments->pluck('name')->implode(' · ') ?: '—');
        $row = fn (User $u, bool $full) => [$u->employee_id ?: ($u->role === 'partner' ? 'P-'.$u->id : '—'), $deptNames($u), $u->job_title ?: '[Job title]', $u->roleLabel(), $u->status, $u->name, $full ? $u->email : '', $u->photoUrl(), $u->id];   // photo at [7], id at [8]
        $out['users'] = $isAdmin ? $users->map(fn ($u) => $row($u, true))->values()
            : (Access::canManageAttendance($me) ? $users->where('role', '!=', 'partner')->where('status', 'Active')->map(fn ($u) => $row($u, false))->values() : []);
        $out['accounts'] = []; $out['resetReqs'] = [];
        if ($isAdmin) {
            foreach ($users as $u) {
                if ($u->password) $out['accounts'][$u->email] = ['set' => optional($u->password_set_at)->toIso8601String() ?? now()->toIso8601String()];
                if ($u->reset_requested_at) $out['resetReqs'][$u->email] = $u->reset_requested_at->format('j M, H:i');
            }
        }
        $out['dir'] = (! $partner || Access::can($me, 'directory')) ? $users->where('role', '!=', 'partner')->where('status', 'Active')->values()->map(function ($u, $i) {
            $m = Access::lineManager($u);
            return ['id' => $u->id, 'ini' => $u->initials(), 'd' => optional($u->departments->first())->name ?? '—', 'ds' => $u->departments->pluck('name')->implode(' · ') ?: '—', 'photo' => $u->photoUrl(), 'dk' => optional($u->departments->first())->key,
                'cls' => ['', 'p', 'b'][$i % 3], 'n' => $u->name, 't' => $u->job_title ?: '', 'email' => $u->email, 'phone' => $u->phone ?: '', 'loc' => $u->location ?: '',
                'mgr' => $m ? $m->name : '', 'mgrT' => $m ? ($m->job_title ?: $m->roleLabel()) : ''];
        })->values() : [];

        // ---------- document links ----------
        $docs = array_fill_keys($depts->pluck('key')->all(), []);
        foreach (DocumentLink::with(['department', 'creator'])->latest()->get() as $d) {
            if (! Access::canSeeDoc($me, $d)) continue;
            $docs[$d->department->key][] = ['id' => (string) $d->id, 'dept' => $d->department->key, 'name' => $d->title, 'cat' => $d->category, 'url' => $d->url,
                'level' => $d->level, 'people' => (array) $d->people, 'type' => $d->type, 'by' => optional($d->creator)->name ?? '[Name]', 'date' => Fmt::day($d->updated_at),
                'canEdit' => Access::canEditDoc($me, $d)];
        }
        $out['docs'] = $docs;

        // ---------- content ----------
        $companyCats = ['Company', 'C-Suite', 'IT', 'HR'];
        $out['news'] = Access::can($me, 'news') ? NewsPost::with('author')->whereNotNull('published_at')->where('published_at', '<=', now())->latest('published_at')->limit(50)->get()
            ->filter(function ($n) use ($me, $depts, $companyCats) {
                if (in_array($n->category, $companyCats, true)) return true;
                $d = $depts->firstWhere('name', $n->category);
                return ! $d || Access::canSeeDept($me, $d->key);
            })->map(fn ($n) => ['id' => (string) $n->id, 'cat' => $n->category, 'icon' => $n->icon, 'bg' => self::TONES[$n->tone][0] ?? 'var(--sky)', 'fg' => self::TONES[$n->tone][1] ?? 'var(--blue)',
                'title' => $n->title, 'body' => $n->body ?? '', 'date' => Fmt::day($n->published_at), 'author' => optional($n->author)->name ?? ''])->values() : [];
        $rsvp = $me->id ? DB::table('event_rsvps')->where('user_id', $me->id)->pluck('event_id')->all() : [];
        $out['events'] = Access::can($me, 'events') ? Event::orderByRaw('starts_at is null, starts_at')->get()
            ->filter(fn ($e) => ! $e->starts_at || $e->starts_at->gte(now()->subDay()))
            ->map(fn ($e) => ['id' => (string) $e->id, 't' => $e->title, 'when' => $e->when_text ?: ($e->starts_at ? $e->starts_at->format('D j M · H:i') : ''), 'where' => $e->location ?? '',
                'host' => $e->host ?? '', 'mon' => $e->starts_at ? strtoupper($e->starts_at->format('M')) : 'MMM', 'dd' => $e->starts_at ? $e->starts_at->format('d') : 'DD', 'desc' => $e->description ?? ''])->values() : [];
        $out['rsvp'] = array_fill_keys(array_map('strval', $rsvp), true);
        $out['monthTags'] = MonthTag::all()->mapWithKeys(fn ($t) => [$t->year.'-'.$t->month => ['tag' => $t->tag, 'note' => $t->note ?? '']]);
        $out['guides'] = Guide::where('published', true)->orderBy('position')->get()->map(fn ($g) => ['id' => $g->slug, 'chip' => $g->chip, 't' => $g->title, 'd' => $g->summary ?? '', 'i' => $g->icon, 'steps' => (array) $g->steps])->values();
        $out['products'] = Product::where('published', true)->orderBy('position')->get()->map(fn ($p) => ['id' => $p->slug, 'chip' => $p->chip, 't' => $p->title, 'd' => $p->summary ?? '', 'i' => $p->icon, 'body' => $p->body ?? ''])->values();

        // ---------- leave ----------
        $out['leave'] = LeaveRequest::where('user_id', $me->id)->latest()->limit(20)->get()->map(fn ($r) => [
            'id' => (string) $r->id, 'type' => $r->type.' · '.$r->days.' day'.($r->days === 1 ? '' : 's'),
            'meta' => Fmt::short($r->start_date).' – '.Fmt::day($r->end_date).' · submitted '.Fmt::short($r->created_at),
            'done' => $r->rejected_stage ?? $r->stage, 'rej' => $r->rejected_stage, 'status' => $r->rejected_stage !== null ? 'Rejected' : $r->status,
            'cls' => $r->rejected_stage !== null ? 'b-res' : ($r->stage > 3 ? 'b-solid' : 'b-all')])->map(fn ($x) => array_filter($x, fn ($v) => $v !== null))->values();
        $out['leaveQ'] = LeaveRequest::with('user.departments')->whereNull('rejected_stage')->where('stage', '<=', 3)->get()
            ->filter(fn ($r) => Workflow::leaveCanAct($me, $r))->map(fn ($r) => ['id' => (string) $r->id, 'who' => $r->user->whoLine(),
                't' => $r->type.' · '.Fmt::short($r->start_date).' – '.Fmt::day($r->end_date).' · '.$r->days.' days', 'stage' => (int) $r->stage])->values();

        // ---------- expense claims ----------
        $claimRow = fn (ExpenseClaim $c) => array_filter([
            'ref' => $c->ref, 'type' => $c->title, 'to' => $c->route_to,
            'meta' => $c->kind === 'coo'
                ? Fmt::naira($c->total).' · '.$c->category.' · '.(optional($c->department)->name ?? '').' · submitted '.Fmt::short($c->created_at)
                : Fmt::naira($c->total).' · '.(optional($c->department)->name ?? '').' · submitted '.Fmt::short($c->created_at),
            'done' => $c->rejected_stage ?? $c->stage, 'rej' => $c->rejected_stage, 'status' => Workflow::claimStatus($c),
            'cls' => $c->rejected_stage !== null ? 'b-res' : ($c->stage >= Workflow::claimLastStage($c) ? 'b-solid' : 'b-all'),
            'lines' => $c->lines->map(fn ($l) => ['id' => $l->id, 'cat' => $l->category, 'desc' => $l->description, 'amt' => $l->amount, 'rc' => $l->receipt_name])->values(),
        ], fn ($v) => $v !== null);
        $out['claims'] = ExpenseClaim::with(['department', 'lines'])->where('kind', 'staff')->where('user_id', $me->id)->latest()->limit(30)->get()->map($claimRow)->values();
        $out['expQ'] = ExpenseClaim::with(['user.departments', 'department'])->where('kind', 'staff')->whereNull('rejected_stage')->get()
            ->filter(fn ($c) => $c->stage < Workflow::claimLastStage($c) && Workflow::claimCanAct($me, $c))
            ->map(fn ($c) => ['ref' => $c->ref, 'who' => $c->user->whoLine(), 't' => $c->title, 'amt' => Fmt::naira($c->total), 'to' => $c->route_to, 'done' => (int) $c->stage])->values();
        $seeAllCoo = Access::inDept($me, 'coo') || $me->role === 'coo' || Access::isFin($me);
        $out['cooClaims'] = ExpenseClaim::with(['user', 'department', 'lines'])->where('kind', 'coo')->latest()->limit(60)->get()
            ->filter(fn ($c) => $seeAllCoo || $c->user_id === $me->id || Workflow::claimCanAct($me, $c))
            ->map(fn ($c) => $claimRow($c) + ['act' => Workflow::claimCanAct($me, $c) && $c->stage < 6])->values();

        // ---------- IT helpdesk ----------
        $ticketQ = Ticket::query()->latest();
        if (! Access::isIt($me)) $ticketQ->where('user_id', $me->id);
        $out['tickets'] = Access::can($me, 'it') ? $ticketQ->limit(200)->get()->map(fn ($k) => array_filter([
            'id' => '#'.$k->ref, 's' => $k->subject, 'c' => $k->category, 'who' => $k->assignee ?: '[Unassigned]', 'prio' => $k->priority,
            'created' => Fmt::ms($k->created_at), 'firstResp' => Fmt::ms($k->first_response_at), 'closedAt' => Fmt::ms($k->closed_at),
            'st' => $k->status, 'paused' => $k->paused_minutes ?: null, 'pauseAt' => Fmt::ms($k->pause_started_at)], fn ($v) => $v !== null))->values() : [];
        $eqQ = EquipmentRequest::with('user.departments')->latest();
        if (! Access::isHR($me)) $eqQ->where('user_id', $me->id);
        $out['hrReqs'] = $eqQ->limit(100)->get()->map(fn ($q) => ['ref' => $q->ref, 'item' => $q->item,
            'why' => $q->reason.($q->needed_by ? ' · needed by '.Fmt::short($q->needed_by) : ''),
            'by' => ($q->user_id === $me->id ? 'You · ' : $q->user->name.' · ').(optional($q->user->departments->first())->name ?? ''),
            'st' => $q->status, 'cls' => Workflow::cls($q->status)])->values();

        // ---------- finance ----------
        $feQ = FinanceEnquiry::latest();
        if (! Access::isFin($me)) $feQ->where('user_id', $me->id);
        $out['finReqs'] = $feQ->limit(100)->get()->map(fn ($f) => ['ref' => $f->ref, 'type' => 'Enquiry · '.$f->subject.($f->user_id !== $me->id ? ' · '.optional($f->user)->name : ''),
            'amt' => '—', 'st' => $f->status, 'cls' => Workflow::cls($f->status)])->values();

        // ---------- attendance ----------
        $todayRec = Attendance::where('user_id', $me->id)->whereDate('date', $today)->first();
        $out['clock'] = ['in' => Fmt::ms(optional($todayRec)->clock_in), 'out' => Fmt::ms(optional($todayRec)->clock_out), 'mode' => optional($todayRec)->mode ?? ''];
        $out['attLog'] = Attendance::where('user_id', $me->id)->whereDate('date', '<', $today)->latest('date')->limit(10)->get()->map(fn ($a) => [
            'd' => $a->date->format('D d M'), 'i' => Fmt::hm($a->clock_in), 'o' => $a->clock_out ? Fmt::hm($a->clock_out) : 'Not clocked out',
            'h' => $a->clock_out ? Fmt::dur($a->clock_in, $a->clock_out) : '—', 'st' => $a->late ? 'Late' : 'On time', 'cls' => $a->late ? 'b-conf' : 'b-solid', 'w' => $a->mode])->values();
        $canTeam = Access::canManageAttendance($me) || Access::isMgr($me);
        if ($canTeam) {
            $scope = $users->where('status', 'Active')->where('role', '!=', 'partner')->where('id', '!=', $me->id)
                ->filter(fn ($u) => Access::canManageAttendance($me) || in_array($me->role, ['ceo', 'coo'], true) || in_array(Access::primaryDept($me), Access::memberOf($u), true));
            $recs = Attendance::whereDate('date', $today)->get()->keyBy('user_id');
            $out['attTeam'] = $scope->map(function ($u) use ($recs) { $a = $recs->get($u->id);
                return ['name' => $u->name, 'dept' => optional($u->departments->first())->name ?? '—', 'i' => $a ? Fmt::hm($a->clock_in) : '—',
                    'st' => $a ? ($a->late ? 'Late' : 'On time') : 'Not clocked in', 'w' => $a ? $a->mode : '—']; })->values();
        }
        $who = fn (User $u) => $u->id === $me->id ? 'You' : $u->name;
        $tripQ = Trip::with('user')->whereDate('to_date', '>=', $today->copy()->subDays(1));
        if (! Access::canManageAttendance($me)) $tripQ->where('user_id', $me->id);
        $out['remote'] = $tripQ->orderBy('from_date')->get()->map(fn ($t) => ['id' => $t->id, 'who' => $who($t->user), 'uid' => $t->user_id, 'type' => 'Trip',
            'from' => $t->from_date->toDateString(), 'to' => $t->to_date->toDateString(), 'note' => $t->note ?? '', 'by' => 'HR'])->values();
        $wfhUsers = Access::canManageAttendance($me) ? $users->whereNotNull('wfh_day') : collect([$me])->whereNotNull('wfh_day');
        $out['wfhDay'] = (object) $wfhUsers->mapWithKeys(fn ($u) => [$who($u) => ['day' => (int) $u->wfh_day, 'from' => optional($u->wfh_from)->toDateString() ?? $today->toDateString(), 'by' => 'HR', 'uid' => $u->id]])->all();

        // ---------- daily tracker ----------
        $mine = TrackerSubmission::with('comments.user')->where('user_id', $me->id)->latest('date')->limit(30)->get();
        $out['trk'] = $mine->map(fn ($t) => ['id' => $t->id, 'iso' => $t->date->toDateString(), 'at' => Fmt::hm($t->created_at), 'rows' => $t->rows, 'next' => $t->next_plan ?? '',
            'blk' => $t->blockers ?? '', 'dept' => $t->department_name ?? '', 'file' => $t->file_name ?? ''])->values();
        $trkMgr = []; $trkComments = [];
        foreach ($mine as $t) {
            $trkMgr['me-'.$t->id] = ['st' => $t->mgr_status, 'note' => $t->mgr_note ?? '', 'at' => Fmt::hm($t->mgr_at), 'by' => optional($t->manager)->name ?? ''];
            $trkComments['me-'.$t->id] = $t->comments->map(fn ($c) => ['by' => optional($c->user)->name ?? '', 'at' => Fmt::hm($c->created_at), 't' => $c->body])->values();
        }
        $team = [];
        if (Access::isMgr($me)) {
            $scope = $users->where('status', 'Active')->where('role', '!=', 'partner')->where('id', '!=', $me->id)
                ->filter(fn ($u) => in_array($me->role, ['ceo', 'coo'], true) || Access::isLineManagerOf($me, $u) || in_array(Access::primaryDept($me), Access::memberOf($u), true));
            $subs = TrackerSubmission::with('comments.user')->whereIn('user_id', $scope->pluck('id'))->whereDate('date', '>=', $today->copy()->subDays(7))->latest('date')->get();
            $todayIds = [];
            foreach ($subs as $s) {
                $u = $users->firstWhere('id', $s->user_id);
                $k = 't-'.$s->id;
                if ($s->date->isSameDay($today)) $todayIds[$s->user_id] = true;
                $team[] = ['k' => $k, 'name' => $u->name, 'dept' => $s->department_name ?: (optional($u->departments->first())->name ?? ''), 'st' => 'Submitted', 'at' => Fmt::hm($s->created_at),
                    'file' => $s->file_name ?? '', 'rows' => $s->rows, 'next' => $s->next_plan ?? '', 'blk' => $s->blockers ?? '', 'mgr' => $s->mgr_status, 'iso' => $s->date->toDateString(),
                    'canDecide' => Workflow::trackerCanDecide($me, $s)];
                $trkMgr[$k] = ['st' => $s->mgr_status, 'note' => $s->mgr_note ?? '', 'at' => Fmt::hm($s->mgr_at), 'by' => optional($s->manager)->name ?? ''];
                $trkComments[$k] = $s->comments->map(fn ($c) => ['by' => optional($c->user)->name ?? '', 'at' => Fmt::hm($c->created_at), 't' => $c->body])->values();
            }
            foreach ($scope as $u) {
                if (empty($todayIds[$u->id])) $team[] = ['k' => 'u-'.$u->id, 'name' => $u->name, 'dept' => optional($u->departments->first())->name ?? '', 'st' => 'Missing', 'at' => '—', 'file' => '',
                    'rows' => [], 'next' => '', 'blk' => '', 'mgr' => 'Pending', 'iso' => $today->toDateString()];
            }
        }
        $out['team'] = $team; $out['trkMgr'] = (object) $trkMgr; $out['trkComments'] = (object) $trkComments;

        // ---------- inventory ----------
        $canInv = Access::canManageInventory($me);
        $out['inv'] = Access::can($me, 'forms') ? InventoryItem::orderBy('code')->get()->map(fn ($i) => ['code' => $i->code, 'item' => $i->item, 'cat' => $i->category, 'loc' => $i->location ?? '', 'qty' => $i->qty, 're' => $i->reorder])->values() : [];
        $irQ = InventoryRequest::with(['item', 'user'])->latest();
        if (! $canInv) $irQ->where('user_id', $me->id);
        $out['invReq'] = $irQ->limit(100)->get()->map(fn ($r) => ['ref' => $r->ref, 'item' => optional($r->item)->item ?? '', 'qty' => $r->qty,
            'by' => ($r->user_id === $me->id ? 'You' : optional($r->user)->name).' · '.($r->reason ?: '—'), 'st' => $r->status, 'cls' => Workflow::cls($r->status)])->values();
        $out['invLog'] = $canInv ? InventoryMovement::with('user')->latest()->limit(30)->get()->map(fn ($m) => ['w' => $m->created_at->format('j M, H:i'), 't' => $m->text, 'who' => optional($m->user)->name ?? ''])->values() : [];
        $out['canInv'] = $canInv;

        // ---------- notifications ----------
        $out['notifs'] = HubNotification::where('user_id', $me->id)->latest()->limit(40)->get()->map(fn ($n) => ['id' => $n->id, 'for' => $n->kind === 'hr' ? 'hr' : 'me', 'kind' => $n->kind,
            't' => $n->title, 's' => $n->body ?? '', 'h' => $n->href ?: '#/home', 'read' => (bool) $n->read_at])->values();

        return response()->json($out);
    }
}

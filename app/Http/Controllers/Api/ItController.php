<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EquipmentRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access;
use App\Support\Notify;
use App\Support\Recipients;
use App\Support\Refs;
use App\Support\Sla;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** IT Helpdesk tickets with SLA, and laptop / equipment requests (these go straight to HR). */
class ItController extends Controller
{
    public const CATS = ['Laptop / hardware', 'Email & Microsoft 365', 'Network / Wi-Fi / VPN', 'Software', 'Portal / system access', 'Other'];
    public const STATUSES = ['open', 'prog', 'wait', 'esc', 'done'];

    public function store(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'it'), 403);
        $d = $r->validate([
            'subject' => ['required', 'string', 'max:200'],
            'category' => ['required', Rule::in(self::CATS)],
            'priority' => ['required', Rule::in(array_keys(config('sabihub.sla')))],
            'to' => ['nullable', 'array', 'max:50'],
            'description' => ['nullable', 'string', 'max:5000'],
            'attachment' => ['nullable', 'file', 'max:'.config('sabihub.max_upload_kb')],
        ]);
        $to = Recipients::pick('it', $r->input('to'), (int) $me->id);
        $assigned = Recipients::users($to);

        $t = Ticket::create(['user_id' => $me->id, 'subject' => $d['subject'], 'category' => $d['category'], 'priority' => $d['priority'],
            'sent_to' => $to, 'assignee' => mb_substr(implode(', ', Recipients::names($assigned)), 0, 250), 'description' => $d['description'] ?? null, 'status' => 'open']);
        Refs::assign($t, 'IT');
        if ($file = $r->file('attachment')) {
            $t->update(['attachment_path' => $file->store('tickets/'.$t->id, config('sabihub.files_disk')), 'attachment_name' => mb_substr($file->getClientOriginalName(), 0, 190)]);
        }
        $this->tell($t, $me, $assigned, true);
        return response()->json(['ok' => true, 'id' => '#'.$t->ref]);
    }

    /** Everyone it is assigned to, and separately the rest of the IT team so the ticket is never missed */
    private function tell(Ticket $t, User $actor, array $assigned, bool $new): void
    {
        $info = ['Priority' => $t->priority, 'Category' => $t->category, 'Raised by' => $t->user->name];
        Notify::users($assigned, "Ticket #{$t->ref} was assigned to you", $t->subject, '#/it', 'assigned', $actor, $info);
        if ($new) Notify::users(array_filter(self::team(), fn ($u) => ! Recipients::has($u, $assigned)), "New {$t->priority} ticket #{$t->ref}", $t->subject, '#/it', 'sent', $actor, $info + ['Assigned to' => $t->assignee]);
    }

    /** The IT team, plus every IT Admin */
    public static function team(): array
    {
        $out = [];
        foreach (array_merge(Recipients::itTeam(), Notify::role('admin')->all()) as $u) $out[$u->id] = $u;
        return array_values($out);
    }

    /** IT admin sets status / assignee. Waiting pauses the SLA clock; resolved closes the ticket. */
    public function update(Request $r, string $ref)
    {
        $me = $r->user();
        abort_unless(Recipients::onItTeam($me), 403, 'Only the IT team can change a ticket.');
        $t = Ticket::where('ref', ltrim($ref, '#'))->firstOrFail();
        abort_if($t->status === 'done', 422, 'This ticket is closed.');
        $d = $r->validate(['status' => ['nullable', Rule::in(self::STATUSES)], 'to' => ['nullable', 'array', 'max:50']]);

        $before = array_map('intval', (array) $t->sent_to);
        $new = [];
        if ($r->input('to')) {
            $to = Recipients::pick('it', $r->input('to'));
            $new = Recipients::users(array_values(array_diff($to, $before)));
            $t->sent_to = $to;
            $t->assignee = mb_substr(implode(', ', Recipients::names(Recipients::users($to))), 0, 250);
        }
        if (! empty($d['status']) && $d['status'] !== $t->status) {
            $terms = Sla::terms($t->priority);
            if ($t->status === 'wait' && $t->pause_started_at) {
                $t->paused_minutes += Sla::minutes($t->pause_started_at, now(), $terms['all_day']);
                $t->pause_started_at = null;
            }
            if ($d['status'] === 'wait') $t->pause_started_at = now();
            if ($d['status'] !== 'open' && ! $t->first_response_at) $t->first_response_at = now();
            $t->status = $d['status'];
            if ($d['status'] === 'done') {
                $t->closed_at = now();
                Notify::user($t->user, "Ticket #{$t->ref} resolved and closed", $t->subject, '#/it/closed', 'result', $me);
            }
        }
        $t->save();
        if ($new) $this->tell($t, $me, $new, false);
        return response()->json(['ok' => true]);
    }

    /** The requester (or IT) can escalate an open ticket to the IT lead. */
    public function escalate(Request $r, string $ref)
    {
        $me = $r->user();
        $t = Ticket::where('ref', ltrim($ref, '#'))->firstOrFail();
        abort_unless($t->user_id === $me->id || Recipients::onItTeam($me), 403);
        abort_unless(in_array($t->status, ['open', 'prog'], true), 422, 'Only open or in-progress tickets can be escalated.');
        $t->update(['status' => 'esc']);
        Notify::users(self::team(), "Ticket #{$t->ref} has been escalated", $t->subject, '#/it', 'approve', $me);
        return response()->json(['ok' => true]);
    }

    /** The HR people it was sent to, and the Head of HR */
    public static function hrCanSee(User $u, EquipmentRequest $q): bool
    {
        return Access::headsDept($u, 'hr') || Access::isHR($u) && Recipients::has($u, Recipients::sent($q->sent_to, 'hr', (int) $q->user_id));
    }

    public function storeEquipment(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'it') && ! Access::isPartner($me), 403);
        $d = $r->validate(['item' => ['required', Rule::in(['Laptop', 'Monitor', 'Phone / test handset', 'Headset', 'Other equipment'])],
            'why' => ['required', 'string', 'max:1000'], 'needed_by' => ['nullable', 'date'], 'to' => ['nullable', 'array', 'max:50']], ['why.required' => 'Say why you need it.']);
        $to = Recipients::pick('hr', $r->input('to'), (int) $me->id);
        $q = EquipmentRequest::create(['sent_to' => $to, 'user_id' => $me->id, 'item' => $d['item'], 'reason' => $d['why'], 'needed_by' => $d['needed_by'] ?? null, 'status' => 'With HR']);
        Refs::assign($q, 'HR-EQ');
        Notify::users(Recipients::users($to), "Equipment request {$q->ref} · {$q->item}", mb_substr($d['why'], 0, 60), '#/hr', 'hr', $me);
        return response()->json(['ok' => true, 'ref' => $q->ref]);
    }

    public function decideEquipment(Request $r, string $ref)
    {
        $me = $r->user();
        abort_unless(Access::isHR($me), 403, 'Only HR decides equipment requests.');
        $q = EquipmentRequest::where('ref', $ref)->firstOrFail();
        abort_unless(self::hrCanSee($me, $q), 403, 'This request wasn’t sent to you.');
        abort_if($q->status !== 'With HR' || $q->user_id === $me->id, 422, 'This request isn’t waiting for you.');
        $ok = (bool) $r->validate(['approve' => ['required', 'boolean']])['approve'];
        $q->update(['status' => $ok ? 'Approved by HR' : 'Declined by HR']);
        Notify::user($q->user, 'HR '.($ok ? 'approved' : 'declined').' your '.strtolower($q->item).' request', $q->ref, '#/it/equipment', 'result', $me);
        return response()->json(['ok' => true]);
    }
}

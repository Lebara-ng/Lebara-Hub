<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EquipmentRequest;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access;
use App\Support\Notify;
use App\Support\Refs;
use App\Support\Sla;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** IT Helpdesk tickets with SLA, and laptop / equipment requests (these go straight to HR). */
class ItController extends Controller
{
    public const CATS = ['Laptop / hardware', 'Email & Microsoft 365', 'Network / Wi-Fi / VPN', 'Software', 'Portal / system access', 'Other'];
    public const STATUSES = ['open', 'prog', 'wait', 'esc', 'done'];

    private function agents(): array
    {
        return array_values((array) Setting::getValue('it_agents', []));
    }

    public function store(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'it'), 403);
        $d = $r->validate([
            'subject' => ['required', 'string', 'max:200'],
            'category' => ['required', Rule::in(self::CATS)],
            'priority' => ['required', Rule::in(array_keys(config('sabihub.sla')))],
            'assignee' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'attachment' => ['nullable', 'file', 'max:'.config('sabihub.max_upload_kb')],
        ], ['assignee.required' => 'Choose who the ticket is assigned to.']);
        $agents = $this->agents();
        abort_if($agents && ! in_array($d['assignee'], $agents, true), 422, 'Choose someone from the IT team list.');

        $t = Ticket::create(['user_id' => $me->id, 'subject' => $d['subject'], 'category' => $d['category'], 'priority' => $d['priority'],
            'assignee' => $d['assignee'], 'description' => $d['description'] ?? null, 'status' => 'open']);
        Refs::assign($t, 'IT');
        if ($file = $r->file('attachment')) {
            $t->update(['attachment_path' => $file->store('tickets/'.$t->id, config('sabihub.files_disk')), 'attachment_name' => mb_substr($file->getClientOriginalName(), 0, 190)]);
        }
        $this->tellAssignee($t, $me);
        Notify::users(User::where('role', 'admin')->where('status', 'Active')->where('name', '!=', $t->assignee)->get(), "New {$t->priority} ticket #{$t->ref}", $t->subject.' · '.$t->assignee, '#/it', 'approve', $me);
        return response()->json(['ok' => true, 'id' => '#'.$t->ref]);
    }

    /** The IT team list holds names, so the assignee is emailed when a name matches an active account in Users & access. */
    private function tellAssignee(Ticket $t, User $actor): void
    {
        Notify::user(User::where('name', $t->assignee)->where('status', 'Active')->first(), "Ticket #{$t->ref} was assigned to you", $t->subject, '#/it', 'assigned', $actor,
            ['Priority' => $t->priority, 'Category' => $t->category, 'Raised by' => $t->user->name]);
    }

    /** IT admin sets status / assignee. Waiting pauses the SLA clock; resolved closes the ticket. */
    public function update(Request $r, string $ref)
    {
        $me = $r->user();
        abort_unless(Access::isIt($me), 403, 'Only IT admin can change a ticket.');
        $t = Ticket::where('ref', ltrim($ref, '#'))->firstOrFail();
        abort_if($t->status === 'done', 422, 'This ticket is closed.');
        $d = $r->validate(['status' => ['nullable', Rule::in(self::STATUSES)], 'assignee' => ['nullable', 'string', 'max:120']]);

        $moved = ! empty($d['assignee']) && $d['assignee'] !== $t->assignee;
        if ($moved) $t->assignee = $d['assignee'];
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
        if ($moved) $this->tellAssignee($t, $me);
        return response()->json(['ok' => true]);
    }

    /** The requester (or IT) can escalate an open ticket to the IT lead. */
    public function escalate(Request $r, string $ref)
    {
        $me = $r->user();
        $t = Ticket::where('ref', ltrim($ref, '#'))->firstOrFail();
        abort_unless($t->user_id === $me->id || Access::isIt($me), 403);
        abort_unless(in_array($t->status, ['open', 'prog'], true), 422, 'Only open or in-progress tickets can be escalated.');
        $t->update(['status' => 'esc']);
        Notify::users(User::where('role', 'admin')->where('status', 'Active')->get(), "Ticket #{$t->ref} has been escalated", $t->subject, '#/it', 'approve', $me);
        return response()->json(['ok' => true]);
    }

    public function storeEquipment(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'it') && ! Access::isPartner($me), 403);
        $d = $r->validate(['item' => ['required', Rule::in(['Laptop', 'Monitor', 'Phone / test handset', 'Headset', 'Other equipment'])],
            'why' => ['required', 'string', 'max:1000'], 'needed_by' => ['nullable', 'date']], ['why.required' => 'Say why you need it.']);
        $q = EquipmentRequest::create(['user_id' => $me->id, 'item' => $d['item'], 'reason' => $d['why'], 'needed_by' => $d['needed_by'] ?? null, 'status' => 'With HR']);
        Refs::assign($q, 'HR-EQ');
        Notify::users(Notify::dept('hr'), "Equipment request {$q->ref} · {$q->item}", mb_substr($d['why'], 0, 60), '#/hr', 'hr', $me);
        return response()->json(['ok' => true, 'ref' => $q->ref]);
    }

    public function decideEquipment(Request $r, string $ref)
    {
        $me = $r->user();
        abort_unless(Access::isHR($me), 403, 'Only HR decides equipment requests.');
        $q = EquipmentRequest::where('ref', $ref)->firstOrFail();
        abort_if($q->status !== 'With HR' || $q->user_id === $me->id, 422, 'This request isn’t waiting for you.');
        $ok = (bool) $r->validate(['approve' => ['required', 'boolean']])['approve'];
        $q->update(['status' => $ok ? 'Approved by HR' : 'Declined by HR']);
        Notify::user($q->user, 'HR '.($ok ? 'approved' : 'declined').' your '.strtolower($q->item).' request', $q->ref, '#/it/equipment', 'result', $me);
        return response()->json(['ok' => true]);
    }
}

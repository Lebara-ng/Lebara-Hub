<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryRequest;
use App\Support\Access;
use App\Support\Notify;
use App\Support\Recipients;
use App\Support\Refs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Stock: Finance (and IT admin) add, receive and issue items; anyone can request an item. */
class InventoryController extends Controller
{
    private function manager(Request $r)
    {
        abort_unless(Access::canManageInventory($r->user()), 403, 'Only Finance manages stock.');
        return $r->user();
    }

    public function store(Request $r)
    {
        $me = $this->manager($r);
        $d = $r->validate(['name' => ['required', 'string', 'max:160'], 'cat' => ['nullable', 'string', 'max:80'], 'loc' => ['nullable', 'string', 'max:120'],
            'qty' => ['nullable', 'integer', 'min:0'], 'reorder' => ['nullable', 'integer', 'min:0']], ['name.required' => 'Enter the item name.']);
        $i = InventoryItem::create(['item' => $d['name'], 'category' => ($d['cat'] ?? '') ?: 'Other', 'location' => $d['loc'] ?? null, 'qty' => $d['qty'] ?? 0, 'reorder' => $d['reorder'] ?? 0]);
        Refs::assign($i, 'INV', 'code');
        InventoryMovement::create(['inventory_item_id' => $i->id, 'user_id' => $me->id, 'text' => "Added {$i->item} ({$i->code}) with {$i->qty} in stock"]);
        return response()->json(['ok' => true, 'code' => $i->code]);
    }

    public function move(Request $r, string $code)
    {
        $me = $this->manager($r);
        $d = $r->validate(['type' => ['required', Rule::in(['issue', 'recv'])], 'qty' => ['required', 'integer', 'min:1'], 'who' => ['nullable', 'string', 'max:160']],
            ['qty.min' => 'Enter a quantity of 1 or more.']);
        abort_if($d['type'] === 'issue' && empty($d['who']), 422, 'Say who the stock was issued to.');
        return DB::transaction(function () use ($code, $d, $me) {
            $i = InventoryItem::where('code', $code)->lockForUpdate()->firstOrFail();
            if ($d['type'] === 'issue') {
                abort_if($d['qty'] > $i->qty, 422, "Only {$i->qty} in stock.");
                $i->decrement('qty', $d['qty']);
                $text = "Issued {$d['qty']} × {$i->item} to {$d['who']}";
            } else {
                $i->increment('qty', $d['qty']);
                $text = "Received {$d['qty']} × {$i->item}".(! empty($d['who']) ? " from {$d['who']}" : '');
            }
            InventoryMovement::create(['inventory_item_id' => $i->id, 'user_id' => $me->id, 'text' => $text]);
            return response()->json(['ok' => true, 'message' => $text]);
        });
    }

    public function request(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'forms'), 403);
        $d = $r->validate(['code' => ['required', 'exists:inventory_items,code'], 'qty' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:200'],
            'to' => ['nullable', 'array', 'max:50']]);
        $to = Recipients::pick('fin', $r->input('to'), (int) $me->id);
        $i = InventoryItem::where('code', $d['code'])->first();
        $q = InventoryRequest::create(['inventory_item_id' => $i->id, 'user_id' => $me->id, 'qty' => $d['qty'], 'reason' => $d['reason'] ?? null, 'status' => 'Awaiting Finance', 'sent_to' => $to]);
        Refs::assign($q, 'IR');
        $what = "{$d['qty']} × {$i->item}";
        $details = array_filter(['Requested by' => $me->name, 'Item' => $what, 'Reason' => $d['reason'] ?? null]);
        $deciding = Recipients::financeApprovers($to, (int) $me->id);
        Notify::users($deciding, "Stock request {$q->ref} is waiting for your approval", $what, '#/inventory', 'approve', $me, $details);
        Notify::users(array_filter(Recipients::financePeople($to, (int) $me->id), fn ($u) => ! Recipients::has($u, $deciding)), "Stock request {$q->ref} was sent to you", $what.' · the Head of Finance approves it', '#/inventory', 'sent', $me, $details);
        return response()->json(['ok' => true, 'ref' => $q->ref]);
    }

    /** The Head of Finance approves or rejects; the stock leaves the store when someone in the Finance team issues it */
    public function decideRequest(Request $r, string $ref)
    {
        $me = $r->user();
        $q = InventoryRequest::with(['item', 'user'])->where('ref', $ref)->firstOrFail();
        abort_unless(Recipients::has($me, Recipients::financeApprovers($q->sent_to, (int) $q->user_id)), 403, 'Only the Head of Finance approves stock requests.');
        $d = $r->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:200']]);
        $ok = $r->boolean('approve');
        $note = trim((string) ($d['note'] ?? ''));
        abort_if(! $ok && $note === '', 422, 'Give a reason, so the requester knows why.');
        $n = InventoryRequest::where('id', $q->id)->where('status', 'Awaiting Finance')->update(['status' => $ok ? 'Approved' : 'Rejected', 'note' => $note ?: null]);
        abort_if($n !== 1, 409, 'This request has already been handled.');
        $what = "{$q->qty} × {$q->item->item}";
        if ($ok) {
            Notify::users(Recipients::financePeople($q->sent_to, (int) $q->user_id), "Stock request {$q->ref} is approved and ready to issue", $what, '#/inventory', 'approve', $me, ['Requested by' => $q->user->name, 'Item' => $what]);
        }
        Notify::user($q->user, "Your stock request {$q->ref} was ".($ok ? 'approved' : 'rejected'), $what, '#/inventory', 'result', $me, array_filter([$ok ? 'Approved by' : 'Rejected by' => $me->name, 'Reason' => $note]));
        return response()->json(['ok' => true, 'message' => "{$q->ref} ".($ok ? 'approved · sent to the Finance team to issue' : 'rejected · the requester is notified')]);
    }

    public function issueRequest(Request $r, string $ref)
    {
        $me = $r->user();
        return DB::transaction(function () use ($ref, $me) {
            $q = InventoryRequest::where('ref', $ref)->lockForUpdate()->firstOrFail();
            abort_unless(Recipients::has($me, Recipients::financePeople($q->sent_to, (int) $q->user_id)), 403, 'This stock request wasn’t sent to you.');
            abort_if($q->status !== 'Approved', 422, $q->status === 'Awaiting Finance' ? 'The Head of Finance has to approve this first.' : 'This request has already been handled.');
            $i = InventoryItem::lockForUpdate()->findOrFail($q->inventory_item_id);
            abort_if($i->qty < $q->qty, 422, "Only {$i->qty} {$i->item} in stock.");
            $i->decrement('qty', $q->qty);
            $q->update(['status' => 'Issued']);
            InventoryMovement::create(['inventory_item_id' => $i->id, 'user_id' => $me->id, 'text' => "Issued {$q->qty} × {$i->item} for request {$q->ref}"]);
            Notify::user($q->user, "Your stock request {$q->ref} has been issued", "{$q->qty} × {$i->item}", '#/inventory', 'result', $me);
            return response()->json(['ok' => true]);
        });
    }
}

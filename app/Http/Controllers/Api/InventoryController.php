<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\InventoryRequest;
use App\Support\Access;
use App\Support\Notify;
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
        $d = $r->validate(['code' => ['required', 'exists:inventory_items,code'], 'qty' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:200']]);
        $i = InventoryItem::where('code', $d['code'])->first();
        $q = InventoryRequest::create(['inventory_item_id' => $i->id, 'user_id' => $me->id, 'qty' => $d['qty'], 'reason' => $d['reason'] ?? null, 'status' => 'Awaiting Finance']);
        Refs::assign($q, 'IR');
        Notify::users(Notify::dept('fin'), "Stock request {$q->ref} · {$d['qty']} × {$i->item}", $me->name, '#/inventory', 'approve', $me);
        return response()->json(['ok' => true, 'ref' => $q->ref]);
    }

    public function issueRequest(Request $r, string $ref)
    {
        $me = $this->manager($r);
        return DB::transaction(function () use ($ref, $me) {
            $q = InventoryRequest::where('ref', $ref)->lockForUpdate()->firstOrFail();
            abort_if($q->status !== 'Awaiting Finance', 422, 'This request has already been handled.');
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

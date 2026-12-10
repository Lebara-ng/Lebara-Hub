<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\ExpenseClaim;
use App\Models\ExpenseLine;
use App\Support\Access;
use App\Support\Fmt;
use App\Support\Notify;
use App\Support\Refs;
use App\Support\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Staff expense claims (approver chosen by the claimant: Finance, HR or COO, then Finance pays)
 * and COO Office opex claims (line manager → COO Office → COO → Finance → paid). Every line needs a receipt.
 */
class ExpenseController extends Controller
{
    public const EXP_CATS = ['Transport', 'Accommodation', 'Meals', 'Airtime & data', 'Field activation', 'Office supplies', 'Other'];
    public const COO_CATS = ['Fuel & power', 'Facilities & maintenance', 'Fleet & logistics', 'Vendor services', 'Office running', 'Security', 'Travel', 'Other'];

    public function store(Request $r)
    {
        return $this->create($r, 'staff');
    }

    public function storeCoo(Request $r)
    {
        return $this->create($r, 'coo');
    }

    private function create(Request $r, string $kind)
    {
        $me = $r->user();
        abort_if(Access::isPartner($me), 403);
        $cats = $kind === 'coo' ? self::COO_CATS : self::EXP_CATS;
        $max = config('sabihub.max_upload_kb');
        $rules = [
            'title' => ['required', 'string', 'max:200'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.date' => ['nullable', 'date'],
            'lines.*.cat' => ['required', Rule::in($cats)],
            'lines.*.desc' => ['nullable', 'string', 'max:300'],
            'lines.*.amt' => ['required', 'numeric', 'min:1'],
            'receipts' => ['required', 'array'],
            'receipts.*' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,heic,webp', 'max:'.$max],
            'confirm' => ['accepted'],
        ];
        if ($kind === 'staff') {
            $rules += ['to' => ['required', Rule::in(['Finance', 'HR', 'COO'])], 'dept' => ['required', 'exists:departments,key']];
        } else {
            $rules += ['dept' => ['required', 'string'], 'category' => ['required', Rule::in(self::COO_CATS)], 'budget_line' => ['nullable', 'string', 'max:120'],
                'pay_to' => ['nullable', 'string', 'max:60'], 'vendor' => ['nullable', 'string', 'max:160'], 'po' => ['nullable', 'string', 'max:60'], 'why' => ['nullable', 'string', 'max:1000']];
        }
        $d = $r->validate($rules, ['receipts.required' => 'Every line needs a receipt before you submit.', 'confirm.accepted' => 'Tick the confirmation box first.',
            'lines.*.amt.min' => 'Add the amount for each line.']);
        abort_if(count($d['receipts']) < count($d['lines']), 422, 'Every line needs a receipt before you submit.');

        $dept = Department::where('key', $d['dept'])->orWhere('name', $d['dept'])->first();
        $total = array_sum(array_map(fn ($l) => (float) $l['amt'], $d['lines']));

        $claim = DB::transaction(function () use ($r, $d, $kind, $me, $dept, $total) {
            $c = ExpenseClaim::create([
                'kind' => $kind, 'user_id' => $me->id, 'title' => $d['title'], 'route_to' => $d['to'] ?? null, 'department_id' => optional($dept)->id,
                'category' => $d['category'] ?? null, 'budget_line' => $d['budget_line'] ?? null, 'pay_to' => $d['pay_to'] ?? null, 'vendor' => $d['vendor'] ?? null,
                'po' => $d['po'] ?? null, 'justification' => $d['why'] ?? null, 'total' => $total, 'stage' => 1,
                'status' => $kind === 'coo' ? Workflow::COO_STAT[1] : Workflow::expStatus($d['to'], 1),
            ]);
            Refs::assign($c, $kind === 'coo' ? 'COO' : 'EX');
            foreach ($d['lines'] as $i => $l) {
                $file = $r->file("receipts.$i");
                $path = $file ? $file->store('receipts/'.$c->id, config('sabihub.files_disk')) : null;
                ExpenseLine::create(['expense_claim_id' => $c->id, 'spent_on' => $l['date'] ?? null, 'category' => $l['cat'], 'description' => $l['desc'] ?? null,
                    'amount' => $l['amt'], 'receipt_path' => $path, 'receipt_name' => $file ? mb_substr($file->getClientOriginalName(), 0, 190) : null]);
            }
            return $c;
        });

        $body = $claim->title.' · '.Fmt::naira($total);
        if ($kind === 'coo') {
            Notify::user(Access::lineManager($me), "COO Office expense claim {$claim->ref} needs your approval", $body, '#/dept/coo/expense', 'approve', $me);
        } else {
            $to = $d['to'];
            Notify::users($to === 'COO' ? Notify::role('coo') : Notify::dept($to === 'HR' ? 'hr' : 'fin'), "Expense claim {$claim->ref} waiting for your approval", $body, '#/expense', 'approve', $me);
        }
        return response()->json(['ok' => true, 'ref' => $claim->ref]);
    }

    public function decide(Request $r, string $ref)
    {
        $me = $r->user();
        $c = ExpenseClaim::with('user.departments')->where('ref', $ref)->firstOrFail();
        abort_unless(Workflow::claimCanAct($me, $c) && $c->stage < Workflow::claimLastStage($c), 403, 'This claim isn’t waiting for you.');
        $d = $r->validate(['approve' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:500']]);
        $stage = (int) $c->stage;
        $c->approvals()->create(['stage' => $stage, 'user_id' => $me->id, 'action' => $d['approve'] ? 'approved' : 'rejected', 'comment' => $d['comment'] ?? null]);
        $href = $c->kind === 'coo' ? '#/dept/coo/expense' : '#/expense';

        if (! $d['approve']) {
            $c->update(['rejected_stage' => $stage, 'status' => 'Rejected']);
            Notify::user($c->user, "Expense claim {$c->ref} was rejected", $c->title, $href, 'info', $me);
            return response()->json(['ok' => true, 'message' => "{$c->ref} rejected · the claimant is notified"]);
        }

        $c->stage = $stage + 1;
        $c->status = Workflow::claimStatus($c);
        $c->save();
        $last = $c->stage >= Workflow::claimLastStage($c);
        $body = $c->title.' · '.Fmt::naira($c->total);

        if ($c->kind === 'coo') {
            if ($c->stage === 2) Notify::users(Notify::dept('coo'), "COO Office review · {$c->ref}", $body, $href, 'approve', $me);
            if ($c->stage === 3) Notify::users(Notify::role('coo'), "COO approval needed · {$c->ref}", $body, $href, 'approve', $me);
            if ($c->stage === 4) Notify::users(Notify::dept('fin'), "COO Office claim {$c->ref} approved · for Finance", $body, $href, 'approve', $me);
        } elseif (! $last && Workflow::expSteps($c->route_to)[$c->stage] === 'Finance payment') {
            Notify::users(Notify::dept('fin'), "Expense claim {$c->ref} approved by {$c->route_to} · ready for payment", $body, $href, 'approve', $me);
        }
        Notify::user($c->user, $last ? "Expense claim {$c->ref} has been paid" : "Expense claim {$c->ref}: ".$c->status, $c->title, $href, 'info', $me);
        return response()->json(['ok' => true, 'message' => $last ? "{$c->ref} marked as paid" : "{$c->ref} · {$c->status}"]);
    }

    /** Receipts open only for the claimant and the people who approve or pay the claim. */
    public function receipt(Request $r, ExpenseLine $line)
    {
        $me = $r->user();
        $c = $line->claim()->with('user')->firstOrFail();
        $allowed = $c->user_id === $me->id || Access::isFin($me) || Workflow::claimCanAct($me, $c)
            || ($c->kind === 'coo' && (Access::inDept($me, 'coo') || $me->role === 'coo')) || in_array($me->role, ['ceo', 'coo'], true);
        abort_unless($allowed && $line->receipt_path, 404);
        return Storage::disk(config('sabihub.files_disk'))->download($line->receipt_path, $line->receipt_name ?? basename($line->receipt_path));
    }
}

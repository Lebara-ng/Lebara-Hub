<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClaimDocument;
use App\Models\Department;
use App\Models\ExpenseClaim;
use App\Models\ExpenseLine;
use App\Models\HubNotification;
use App\Support\Access;
use App\Support\Fmt;
use App\Support\Notify;
use App\Support\Recipients;
use App\Support\Refs;
use App\Support\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Expense claims (EX-) and payment requests (PR-). Both follow the route in Workflow:
 * line manager → Finance review → COO → Finance payment → paid.
 */
class ExpenseController extends Controller
{
    public const EXP_CATS = ['Transport', 'Accommodation', 'Meals', 'Airtime & data', 'Field activation', 'Office supplies', 'Fuel & power',
        'Facilities & maintenance', 'Fleet & logistics', 'Security', 'Other'];

    /** File types the page accepts, with the type each one is served as */
    public const FILE_TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    private function fileRules(): array
    {
        return ['file', 'extensions:'.implode(',', array_keys(self::FILE_TYPES)), 'max:'.config('sabihub.max_upload_kb')];
    }

    /** Expense claim: money the person has already spent. Every line needs a receipt. */
    public function store(Request $r)
    {
        abort_if(Access::isPartner($r->user()), 403);
        $d = $r->validate([
            'title' => ['required', 'string', 'max:200'],
            'dept' => ['required', 'string', 'exists:departments,key'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.date' => ['nullable', 'date'],
            'lines.*.cat' => ['required', Rule::in(self::EXP_CATS)],
            'lines.*.desc' => ['nullable', 'string', 'max:250'],
            'lines.*.amt' => ['required', 'numeric', 'min:0.01', 'max:99999999999'],
            'receipts' => ['required', 'array'],
            'receipts.*' => array_merge(['required'], $this->fileRules()),
            'confirm' => ['accepted'],
            'to' => ['nullable', 'array', 'max:50'],
        ], ['receipts.required' => 'Every line needs a receipt before you submit.', 'confirm.accepted' => 'Tick the confirmation box first.',
            'lines.max' => 'A claim can have up to 20 lines. Split it into two claims.', 'lines.*.amt.min' => 'Enter an amount for every line.',
            'receipts.*.extensions' => 'Receipts must be PDF, JPG, PNG, Word or Excel files.', 'receipts.*.max' => 'Files can be up to 10 MB each.']);
        foreach (array_keys($d['lines']) as $i) {
            abort_unless($r->hasFile("receipts.$i"), 422, 'Every line needs a receipt before you submit.');
        }

        return $this->submit($r, 'exp', $d['dept'], [
            'title' => $d['title'], 'total' => round(array_sum(array_map(fn ($l) => (float) $l['amt'], $d['lines'])), 2),
        ], function (ExpenseClaim $c) use ($r, $d) {
            foreach ($d['lines'] as $i => $l) {
                $file = $r->file("receipts.$i");
                ExpenseLine::create(['expense_claim_id' => $c->id, 'spent_on' => $l['date'] ?? null, 'category' => $l['cat'], 'description' => $l['desc'] ?? null, 'amount' => $l['amt'],
                    'receipt_path' => $file->store('receipts/'.$c->id, config('sabihub.files_disk')), 'receipt_name' => mb_substr($file->getClientOriginalName(), -190)]);
            }
        });
    }

    /** Payment request: Lebara pays a vendor. The invoice is required; the agreement and supporting documents are optional. */
    public function storePayment(Request $r)
    {
        abort_if(Access::isPartner($r->user()), 403);
        $d = $r->validate([
            'title' => ['required', 'string', 'max:200'],
            'dept' => ['required', 'string', 'exists:departments,key'],
            'payee' => ['required', 'string', 'max:160'],
            'amt' => ['required', 'numeric', 'min:0.01', 'max:99999999999'],
            'due' => ['required', 'date'],
            'inv' => ['required', 'string', 'max:80'],
            'bank' => ['required', 'string', 'max:120'],
            'acct' => ['required', 'digits:10'],
            'why' => ['required', 'string', 'max:2000'],
            'to' => ['nullable', 'array', 'max:50'],
            'invoice' => array_merge(['required'], $this->fileRules()),
            'agreement' => array_merge(['nullable'], $this->fileRules()),
            'supporting' => ['nullable', 'array', 'max:10'],
            'supporting.*' => $this->fileRules(),
        ], ['invoice.required' => 'Upload the invoice before you submit.', 'acct.digits' => 'The account number must be 10 digits.',
            'supporting.max' => 'Add up to 10 supporting documents.',
            'invoice.extensions' => 'The invoice must be a PDF, JPG, PNG, Word or Excel file.', 'agreement.extensions' => 'The agreement must be a PDF, JPG, PNG, Word or Excel file.',
            'supporting.*.extensions' => 'Supporting documents must be PDF, JPG, PNG, Word or Excel files.',
            'invoice.max' => 'Files can be up to 10 MB each.', 'agreement.max' => 'Files can be up to 10 MB each.', 'supporting.*.max' => 'Files can be up to 10 MB each.']);

        return $this->submit($r, 'pay', $d['dept'], [
            'title' => $d['title'], 'total' => round((float) $d['amt'], 2), 'vendor' => $d['payee'], 'due_date' => $d['due'], 'invoice_no' => $d['inv'],
            'bank' => $d['bank'], 'account_no' => $d['acct'], 'justification' => $d['why'],
        ], function (ExpenseClaim $c) use ($r) {
            $add = function ($file, string $slot) use ($c) {
                if (! $file) return;
                ClaimDocument::create(['expense_claim_id' => $c->id, 'slot' => $slot, 'path' => $file->store('payments/'.$c->id, config('sabihub.files_disk')),
                    'name' => mb_substr($file->getClientOriginalName(), -190), 'size' => $file->getSize()]);
            };
            $add($r->file('invoice'), 'inv');
            $add($r->file('agreement'), 'agr');
            foreach ((array) $r->file('supporting') as $f) $add($f, 'sup');
        });
    }

    private function submit(Request $r, string $kind, string $deptKey, array $fields, callable $attach)
    {
        $me = $r->user();
        $dept = Department::where('key', $deptKey)->firstOrFail();
        // the first step decides who can be chosen: line managers, or the Finance team when the requester heads the department
        $route = Workflow::claimRoute($me, $dept->key);
        $list = $route[0] === 'mgr' ? 'mgr' : 'fin';
        $sent = [$list => Recipients::pick($list, $r->input('to'), (int) $me->id)];
        $c = DB::transaction(function () use ($kind, $me, $dept, $fields, $attach, $route, $sent) {
            $c = ExpenseClaim::create($fields + ['kind' => $kind, 'user_id' => $me->id, 'department_id' => $dept->id,
                'route' => $route, 'sent_to' => $sent, 'stage' => 1, 'status' => '']);
            $c->status = Workflow::claimStatus($c);
            Refs::assign($c, $kind === 'pay' ? 'PR' : 'EX');
            $attach($c);
            return $c;
        });
        $this->askApprovers($c, $me);
        return response()->json(['ok' => true, 'ref' => $c->ref, 'status' => $c->status]);
    }

    private function askApprovers(ExpenseClaim $c, $actor): void
    {
        // shown in the email; bank details stay out of it on purpose
        $details = array_filter(['Requested by' => $c->user->name, 'Department' => optional($c->department)->name, 'Amount' => Fmt::naira($c->total),
            'Payee' => $c->kind === 'pay' ? $c->vendor : null, 'Invoice number' => $c->invoice_no, 'Payment due' => $c->due_date ? Fmt::day($c->due_date) : null]);
        Notify::users(Workflow::claimApprovers($c), $c->label().' '.$c->ref.(Workflow::claimStage($c) === 'fin2' ? ' is approved and ready for payment' : ' is waiting for your approval'),
            $c->title.' · '.Fmt::naira($c->total), '#/request/'.$c->ref, 'approve', $actor, $details);
        if (Workflow::claimStage($c) === 'fin1') {      // the Finance people it was sent to: they can open it and prepare, the Head approves
            $deciding = Recipients::ids(Workflow::claimApprovers($c));
            $team = array_filter(Recipients::financePeople(((array) $c->sent_to)['fin'] ?? null, (int) $c->user_id), fn ($u) => ! in_array((int) $u->id, $deciding, true));
            Notify::users($team, $c->label().' '.$c->ref.' was sent to you', $c->title.' · '.Fmt::naira($c->total).' · the Head of Finance approves it', '#/request/'.$c->ref, 'sent', $actor, $details);
        }
    }

    /** Approve or reject. `stage` is the step the approver was looking at, so one request can't be moved on twice by accident. */
    public function decide(Request $r, string $ref)
    {
        $me = $r->user();
        $c = ExpenseClaim::with(['user.departments', 'department'])->where('ref', $ref)->firstOrFail();
        $d = $r->validate(['approve' => ['required', 'boolean'], 'stage' => ['required', 'integer'], 'comment' => ['nullable', 'string', 'max:1000'], 'to' => ['nullable', 'array', 'max:50']]);
        $moved = 'Someone has already acted on this request. Refresh to see where it is now.';
        abort_if((int) $d['stage'] !== (int) $c->stage || $c->rejected_stage !== null, 409, $moved);
        abort_unless(Workflow::claimCanAct($me, $c), 403, 'This request isn’t waiting for you.');
        $ok = $r->boolean('approve');
        $note = trim((string) ($d['comment'] ?? ''));
        abort_if(! $ok && $note === '', 422, 'Give a reason, so the requester knows what to fix.');

        $stage = (int) $c->stage;
        $step = Workflow::CLAIM[Workflow::claimStage($c)];
        // the manager who approves it chooses who in Finance gets it next
        $sent = (array) $c->sent_to;
        if ($ok && ($c->route[$stage] ?? null) === 'fin1') $sent['fin'] = Recipients::pick('fin', $r->input('to'), (int) $c->user_id);
        DB::transaction(function () use ($c, $me, $ok, $note, $stage, $step, $moved, $sent) {
            $n = ExpenseClaim::where('id', $c->id)->where('stage', $stage)->whereNull('rejected_stage')->update($ok ? ['stage' => $stage + 1] : ['rejected_stage' => $stage]);
            abort_if($n !== 1, 409, $moved);
            $c->refresh();
            $c->sent_to = $sent;
            $c->status = Workflow::claimStatus($c);
            $c->save();
            $c->approvals()->create(['stage' => $stage, 'user_id' => $me->id, 'action' => $ok ? 'approved' : 'rejected',
                'label' => $ok ? $step['done'] : 'Rejected at '.$step['label'], 'comment' => $note ?: null]);
        });

        $href = '#/request/'.$c->ref;
        HubNotification::where('href', $href)->whereIn('kind', ['approve', 'sent'])->whereNull('read_at')->update(['read_at' => now()]);
        $name = $c->label().' '.$c->ref;
        $body = $c->title.' · '.Fmt::naira($c->total);
        if (! $ok) {
            Notify::user($c->user, $name.' was rejected', $body, $href, 'result', $me, ['Reason' => $note, 'Rejected at' => $step['label'], 'Rejected by' => $me->name]);
            return response()->json(['ok' => true, 'message' => "{$c->ref} rejected · the requester is notified"]);
        }
        if (Workflow::claimPaid($c)) {
            Notify::user($c->user, $name.' has been paid', $body, $href, 'result', $me, array_filter(['Amount' => Fmt::naira($c->total), 'Payment note' => $note]));
            return response()->json(['ok' => true, 'message' => "{$c->ref} marked as paid"]);
        }
        $this->askApprovers($c, $me);
        // the COO's (or CEO's) approval is the final one, so it is emailed; the earlier steps show in the bell
        $final = Workflow::claimStage($c) === 'fin2';
        Notify::user($c->user, $final ? $name.' was approved' : $name.': '.$c->status, $body, $href, $final ? 'result' : 'info', $me, $final ? ['Approved by' => $me->name, 'Next step' => 'Finance makes the payment'] : []);
        return response()->json(['ok' => true, 'message' => "{$c->ref} · {$c->status}"]);
    }

    /** Files open only for people who can open the request itself. */
    public function receipt(Request $r, ExpenseLine $line)
    {
        return $this->send($r, $line->claim, $line->receipt_path, $line->receipt_name);
    }

    public function document(Request $r, ClaimDocument $document)
    {
        return $this->send($r, $document->claim, $document->path, $document->name);
    }

    private function send(Request $r, ?ExpenseClaim $c, ?string $path, ?string $name)
    {
        $disk = Storage::disk(config('sabihub.files_disk'));
        abort_unless($c && $path && Workflow::claimCanSee($r->user(), $c) && $disk->exists($path), 404);
        $name = $name ?: basename($path);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $inline = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true);
        return $disk->response($path, $name, ['Content-Type' => self::FILE_TYPES[$ext] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'], $inline ? 'inline' : 'attachment');
    }
}

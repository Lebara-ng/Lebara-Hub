<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FinanceEnquiry;
use App\Support\Access;
use App\Support\Notify;
use App\Support\Recipients;
use App\Support\Refs;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    public function store(Request $r)
    {
        $me = $r->user();
        abort_unless(Access::can($me, 'forms'), 403);
        $d = $r->validate(['topic' => ['required', Rule::in(['Payment status', 'Expense claim', 'Budget', 'Vendor / invoice', 'Payroll', 'Other'])],
            'reference' => ['nullable', 'string', 'max:60'], 'subject' => ['nullable', 'string', 'max:200'], 'details' => ['nullable', 'string', 'max:5000'], 'to' => ['nullable', 'array', 'max:50']]);
        $to = Recipients::pick('fin', $r->input('to'), (int) $me->id);
        $f = FinanceEnquiry::create(['sent_to' => $to, 'user_id' => $me->id, 'topic' => $d['topic'], 'reference' => $d['reference'] ?? null,
            'subject' => ($d['subject'] ?? '') ?: $d['topic'], 'details' => $d['details'] ?? null, 'status' => 'Sent to Finance']);
        Refs::assign($f, 'FE');
        Notify::users(Recipients::financePeople($to, (int) $me->id), "Finance enquiry {$f->ref} · {$f->topic}", $f->subject, '#/finance', 'approve', $me);
        return response()->json(['ok' => true, 'ref' => $f->ref]);
    }

    /** Finance answers an enquiry (API only for now; the reply shows in the requester's list) */
    public function reply(Request $r, string $ref)
    {
        abort_unless(Access::isFin($r->user()), 403);
        $f = FinanceEnquiry::where('ref', $ref)->firstOrFail();
        abort_unless(Recipients::has($r->user(), Recipients::financePeople($f->sent_to, (int) $f->user_id)), 403, 'This enquiry wasn’t sent to you.');
        $f->update(['reply' => $r->validate(['reply' => ['required', 'string', 'max:5000']])['reply'], 'status' => 'Reply received']);
        Notify::user($f->user, "Finance replied to {$f->ref}", $f->subject, '#/finance', 'result', $r->user(), ['Reply' => mb_substr($f->reply, 0, 600)]);
        return response()->json(['ok' => true]);
    }
}

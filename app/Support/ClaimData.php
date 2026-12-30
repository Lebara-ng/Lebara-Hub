<?php

namespace App\Support;

use App\Models\ExpenseClaim;
use App\Models\User;

/** Expense claims and payment requests, shaped like the page's own list (state.apr) */
class ClaimData
{
    public static function listFor(User $me): array
    {
        if (Access::isPartner($me)) return [];
        $with = ['user.departments', 'department', 'lines', 'documents', 'approvals.user'];
        // everything still open, so nothing waiting is ever missed, plus the most recent finished ones and the person's own
        $open = ExpenseClaim::with($with)->whereNull('rejected_stage')->where('stage', '<=', 4)->get();
        $recent = ExpenseClaim::with($with)->orderByDesc('id')->limit(200)->get();
        $mine = ExpenseClaim::with($with)->where('user_id', $me->id)->orderByDesc('id')->limit(50)->get();
        $all = [];
        foreach ([$open, $recent, $mine] as $set) {
            foreach ($set as $c) $all[$c->id] = $c;
        }
        krsort($all);
        $out = [];
        foreach ($all as $c) {
            if (Workflow::claimCanSee($me, $c)) $out[] = self::row($me, $c);
        }
        return $out;
    }

    private static function row(User $me, ExpenseClaim $c): array
    {
        $at = fn ($d) => $d ? $d->format('j M Y, H:i') : '';
        $log = [['w' => $at($c->created_at), 'a' => 'Submitted', 'p' => $c->user->name, 'n' => '']];
        foreach ($c->approvals->sortBy('id') as $a) {
            $log[] = ['w' => $at($a->created_at), 'a' => $a->label ?: ucfirst($a->action), 'p' => $a->user ? $a->user->name.' · '.$a->user->roleLabel() : '—', 'n' => $a->comment ?? ''];
        }
        $row = [
            'ref' => $c->ref, 'kind' => $c->kind, 'by' => $c->user->email, 'who' => $c->user->name, 'dept' => $c->department ? $c->department->key : '',
            'route' => $c->route, 'done' => (int) $c->stage, 'title' => $c->title, 'amt' => (float) $c->total, 'date' => $at($c->created_at),
            'payee' => $c->kind === 'pay' ? ($c->vendor ?? '') : '', 'inv' => $c->invoice_no ?? '', 'due' => $c->due_date ? $c->due_date->toDateString() : '',
            'bank' => $c->bank ?? '', 'acct' => $c->account_no ?? '', 'why' => $c->justification ?? '',
            'uid' => (int) $c->user_id, 'waitFor' => Workflow::claimStage($c) ? Recipients::names(Workflow::claimApprovers($c)) : [],
            'sentFin' => Workflow::claimAtFinance($c) ? Recipients::names(Recipients::users((array) (((array) $c->sent_to)['fin'] ?? []))) : [],
            'act' => Workflow::claimCanAct($me, $c), 'log' => $log, 'files' => [], 'lines' => [],
        ];
        if ($c->rejected_stage !== null) $row['rejAt'] = (int) $c->rejected_stage;
        foreach ($c->documents as $f) $row['files'][] = ['id' => 'd'.$f->id, 'name' => $f->name, 'size' => (int) $f->size, 'slot' => $f->slot];
        foreach ($c->lines as $l) {
            $row['lines'][] = ['date' => $l->spent_on ? $l->spent_on->toDateString() : '', 'cat' => $l->category, 'desc' => $l->description ?? '', 'amt' => (float) $l->amount,
                'rc' => $l->receipt_name ?? '', 'rcId' => $l->receipt_path ? 'r'.$l->id : ''];
        }
        return $row;
    }
}

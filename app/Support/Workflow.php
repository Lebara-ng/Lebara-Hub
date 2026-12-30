<?php

namespace App\Support;

use App\Models\ExpenseClaim;
use App\Models\LeaveRequest;
use App\Models\TrackerSubmission;
use App\Models\User;

/** Approval routes — the same stages the page shows. Nobody approves their own request. */
class Workflow
{
    // Leave: line manager → COO → HR records it
    public const LEAVE_STATUS = [1 => 'With line manager', 2 => 'With COO', 3 => 'With HR', 4 => 'Approved'];

    public static function leaveCanAct(User $u, LeaveRequest $r): bool
    {
        if ($r->rejected_stage !== null || $r->stage > 3 || $u->id === $r->user_id) return false;
        return match ((int) $r->stage) {
            1 => $u->role === 'ceo' || Recipients::has($u, self::leaveManagers($r)),
            2 => $u->role === 'coo',
            3 => Access::isHR($u),
            default => false,
        };
    }

    /** The managers the requester chose; if none of them can act any more, the usual line manager */
    public static function leaveManagers(LeaveRequest $r): array
    {
        $chosen = array_values(array_filter(Recipients::users((array) $r->sent_to), fn ($x) => Access::isMgr($x) && $x->id !== $r->user_id));
        return $chosen ?: array_filter([Access::lineManager($r->user)]);
    }

    // Expense claims and payment requests share one route. Change CLAIM_FULL to change it for new requests.
    // A claim stores its own route when it is submitted, so later changes never move requests already in progress.
    public const CLAIM_FULL = ['mgr', 'fin1', 'coo', 'fin2'];
    public const CLAIM = [
        'mgr'  => ['label' => 'Line manager',    'status' => 'With line manager',        'done' => 'Approved by line manager'],
        'fin1' => ['label' => 'Finance review',  'status' => 'With Finance for review',  'done' => 'Reviewed by Finance'],
        'coo'  => ['label' => 'COO approval',    'status' => 'With COO',                 'done' => 'Approved by COO'],
        'ceo'  => ['label' => 'CEO approval',    'status' => 'With CEO',                 'done' => 'Approved by CEO'],
        'fin2' => ['label' => 'Finance payment', 'status' => 'With Finance for payment', 'done' => 'Paid by Finance'],
    ];

    /** The head of the chosen department skips the line manager step; the COO's own requests are approved by the CEO. */
    public static function claimRoute(User $u, string $dept): array
    {
        $route = Access::headsDept($u, $dept) ? array_slice(self::CLAIM_FULL, 1) : self::CLAIM_FULL;
        return $u->role === 'coo' ? array_map(fn ($s) => $s === 'coo' ? 'ceo' : $s, $route) : $route;
    }

    /** The step the claim is waiting at, or null when it is paid or rejected */
    public static function claimStage(ExpenseClaim $c): ?string
    {
        return $c->rejected_stage !== null ? null : ($c->route[$c->stage - 1] ?? null);
    }

    public static function claimPaid(ExpenseClaim $c): bool
    {
        return $c->rejected_stage === null && $c->stage > count($c->route);
    }

    public static function claimStatus(ExpenseClaim $c): string
    {
        if ($c->rejected_stage !== null) return 'Rejected';
        return self::claimPaid($c) ? 'Paid' : self::CLAIM[self::claimStage($c)]['status'];
    }

    /** Everyone who can act on the claim now. Never the person who raised it. `sent_to` = {"mgr": [ids], "fin": [ids]} */
    public static function claimApprovers(ExpenseClaim $c): array
    {
        $me = (int) $c->user_id;
        $not = fn (iterable $users) => array_values(array_filter(is_array($users) ? $users : iterator_to_array($users), fn ($u) => (int) $u->id !== $me));
        $sent = (array) $c->sent_to;
        $stage = self::claimStage($c);
        if ($stage === 'mgr') {
            $chosen = array_values(array_filter($not(Recipients::users($sent['mgr'] ?? [])), fn ($u) => Access::isMgr($u)));
            // nobody chosen can act any more: the department's head, then the COO, then the CEO, so nothing gets stuck
            return $chosen ?: ($not(Access::deptHeads(optional($c->department)->key)) ?: ($not(Notify::role('coo')) ?: $not(Notify::role('ceo'))));
        }
        return match ($stage) {
            'fin1' => Recipients::financeApprovers($sent['fin'] ?? null, $me),     // the Head of Finance
            'fin2' => Recipients::financePeople($sent['fin'] ?? null, $me),        // the Finance people it was sent to, or the Head
            'coo', 'ceo' => $not(Notify::role($stage)),
            default => [],
        };
    }

    public static function claimCanAct(User $u, ExpenseClaim $c): bool
    {
        return (int) $u->id !== (int) $c->user_id && Recipients::has($u, self::claimApprovers($c));
    }

    /** True once the claim has reached Finance; before that, Finance staff can't see it */
    public static function claimAtFinance(ExpenseClaim $c): bool
    {
        $i = array_search('fin1', $c->route, true);
        return $i !== false && $c->stage > $i;
    }

    /** Who can open a claim and its files: the requester, the CEO and COO, the chosen department's head, the managers it was sent to,
     *  the Head of Finance and, once it reaches Finance, only the Finance people it was sent to. */
    public static function claimCanSee(User $u, ExpenseClaim $c): bool
    {
        if (Access::isPartner($u)) return false;
        if ((int) $u->id === (int) $c->user_id || in_array($u->role, ['ceo', 'coo'], true) || Access::headsDept($u, 'fin')) return true;
        if ($c->department && Access::headsDept($u, $c->department->key)) return true;
        $sent = (array) $c->sent_to;
        if (in_array((int) $u->id, array_map('intval', $sent['mgr'] ?? []), true)) return true;
        if (self::claimAtFinance($c) && Access::isFin($u) && Recipients::has($u, Recipients::financePeople($sent['fin'] ?? null, (int) $c->user_id))) return true;
        return self::claimCanAct($u, $c);
    }

    // Daily tracker: line manager approves or returns (the CEO and COO can act for anyone). HR is not involved.
    public static function trackerCanDecide(User $u, TrackerSubmission $s): bool
    {
        if ($u->id === $s->user_id) return false;
        return in_array($u->role, ['ceo', 'coo'], true) || Access::isLineManagerOf($u, $s->user);
    }

    public static function cls(string $status): string
    {
        return match (true) {
            in_array($status, ['Approved', 'Paid', 'Approved by HR', 'Issued', 'Reply received'], true) => 'b-solid',
            str_starts_with($status, 'Rejected') || str_starts_with($status, 'Declined') => 'b-res',
            default => 'b-all',
        };
    }
}

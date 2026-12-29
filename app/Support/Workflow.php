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
            1 => Access::isLineManagerOf($u, $r->user),
            2 => $u->role === 'coo',
            3 => Access::isHR($u),
            default => false,
        };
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

    /** Everyone who can act on the claim now. Never the person who raised it. */
    public static function claimApprovers(ExpenseClaim $c): array
    {
        $not = fn (iterable $users) => array_values(array_filter(is_array($users) ? $users : iterator_to_array($users), fn ($u) => $u->id !== $c->user_id));
        $stage = self::claimStage($c);
        if ($stage === 'mgr') {
            // a department without an active head must not hold requests up: the COO stands in, then the CEO
            return $not(Access::deptHeads(optional($c->department)->key)) ?: ($not(Notify::role('coo')) ?: $not(Notify::role('ceo')));
        }
        return match ($stage) {
            'fin1', 'fin2' => $not(Notify::dept('fin')),
            'coo', 'ceo' => $not(Notify::role($stage)),
            default => [],
        };
    }

    public static function claimCanAct(User $u, ExpenseClaim $c): bool
    {
        if ($u->id === $c->user_id) return false;
        return match (self::claimStage($c)) {
            null => false,
            'fin1', 'fin2' => Access::isFin($u),
            'coo' => $u->role === 'coo',
            'ceo' => $u->role === 'ceo',
            default => Access::isMgr($u) && in_array($u->id, array_map(fn ($x) => $x->id, self::claimApprovers($c)), true),
        };
    }

    /** Who can open a claim and its files: the requester, Finance, the CEO and COO, the department's head, and anyone it is waiting for */
    public static function claimCanSee(User $u, ExpenseClaim $c): bool
    {
        if (Access::isPartner($u)) return false;
        return $u->id === $c->user_id || Access::isFin($u) || in_array($u->role, ['ceo', 'coo'], true)
            || ($c->department && Access::headsDept($u, $c->department->key)) || self::claimCanAct($u, $c);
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

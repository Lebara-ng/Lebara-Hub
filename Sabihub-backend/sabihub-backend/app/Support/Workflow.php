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

    // Staff expense claims: Finance → [Submitted, Finance approval, Paid]; HR / COO → [Submitted, X approval, Finance payment, Paid]
    public static function expSteps(string $to): array
    {
        return $to === 'Finance' ? ['Submitted', 'Finance approval', 'Paid'] : ['Submitted', $to.' approval', 'Finance payment', 'Paid'];
    }

    public static function expStatus(string $to, int $stage): string
    {
        $st = self::expSteps($to);
        if ($stage >= count($st) - 1) return 'Paid';
        return $st[$stage] === 'Finance payment' ? 'With Finance for payment' : 'With '.str_replace(' approval', '', $st[$stage]);
    }

    // COO Office claims: line manager → COO Office review → COO → Finance → paid
    public const COO_STAT = ['Draft', 'With line manager', 'With COO Office', 'With COO', 'With Finance', 'Approved · awaiting payment', 'Paid'];

    public static function claimCanAct(User $u, ExpenseClaim $c): bool
    {
        if ($c->rejected_stage !== null || $u->id === $c->user_id) return false;
        if ($c->kind === 'coo') {
            return match ((int) $c->stage) {
                1 => Access::isLineManagerOf($u, $c->user),
                2 => Access::inDept($u, 'coo') || $u->role === 'coo',
                3 => $u->role === 'coo',
                4, 5 => Access::isFin($u),
                default => false,
            };
        }
        $label = self::expSteps($c->route_to)[$c->stage] ?? '';
        return match (true) {
            $label === 'COO approval' => $u->role === 'coo',
            $label === 'HR approval' => Access::isHR($u),
            str_starts_with($label, 'Finance') => Access::isFin($u),
            default => false,
        };
    }

    public static function claimLastStage(ExpenseClaim $c): int
    {
        return $c->kind === 'coo' ? 6 : count(self::expSteps($c->route_to)) - 1;
    }

    public static function claimStatus(ExpenseClaim $c): string
    {
        if ($c->rejected_stage !== null) return 'Rejected';
        return $c->kind === 'coo' ? self::COO_STAT[min(6, $c->stage)] : self::expStatus($c->route_to, $c->stage);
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

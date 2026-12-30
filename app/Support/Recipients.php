<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * Who a request can be sent to. The requester picks one or more people from one of these lists:
 *   mgr = line managers, fin = the Finance request team, it = the IT team, hr = HR staff.
 * Admin chooses the Finance and IT teams in Users & access → Request teams. Being in Finance is not enough to receive requests.
 */
class Recipients
{
    /** @return User[] active people with these ids, in the order they come */
    public static function users(array $ids): array
    {
        return $ids ? self::arr(User::with('departments')->whereIn('id', $ids)->where('status', 'Active')->where('role', '!=', 'partner')->get()) : [];
    }

    private static function arr(iterable $x): array { return is_array($x) ? array_values($x) : array_values(iterator_to_array($x)); }
    public static function ids(array $users): array { return array_values(array_map(fn ($u) => (int) $u->id, $users)); }
    public static function names(array $users): array { return array_values(array_map(fn ($u) => $u->name, $users)); }
    private static function without(array $users, ?int $id): array { return array_values(array_filter($users, fn ($u) => (int) $u->id !== $id)); }

    public static function financeHeads(?int $not = null): array { return self::without(self::arr(Access::deptHeads('fin')), $not); }

    /** The people Admin named, as long as they are still in Finance. Until Admin names anyone, everyone in Finance. */
    public static function financeTeam(): array
    {
        $team = array_values(array_filter(self::users((array) Setting::getValue('finance_team', [])), fn ($u) => Access::isFin($u) && ! Access::headsDept($u, 'fin')));
        return $team ?: array_values(array_filter(self::arr(Notify::dept('fin')), fn ($u) => ! Access::headsDept($u, 'fin')));
    }

    /** The people Admin named; until then, every IT Admin */
    public static function itTeam(): array
    {
        return self::users((array) Setting::getValue('it_team', [])) ?: self::arr(Notify::role('admin'));
    }

    public static function onItTeam(User $u): bool { return Access::isIt($u) || in_array((int) $u->id, self::ids(self::itTeam()), true); }

    /** @return User[] */
    public static function pool(string $list, ?int $not = null): array
    {
        $all = match ($list) {
            'mgr' => self::arr(User::with('departments')->whereIn('role', ['hod', 'ceo', 'coo', 'cso'])->where('status', 'Active')->get()),
            'fin' => self::financeTeam(),
            'it' => self::itTeam(),
            'hr' => self::arr(Notify::dept('hr')),
        };
        $left = self::without($all, $not);
        return $left ?: ($list === 'fin' ? self::financeHeads($not) : ($list === 'it' ? $all : []));
    }

    /** Checks the picked ids against the list and returns them. Never trusts the page. */
    public static function pick(string $list, $picked, ?int $not = null): array
    {
        $ok = self::ids(self::pool($list, $not));
        $ids = array_values(array_unique(array_map('intval', (array) $picked)));
        abort_if(! $ids, 422, $ok ? 'Choose at least one person to send it to.' : 'There is no one to send this to yet. Ask Admin to check Request teams in Users & access.');
        abort_if(array_diff($ids, $ok), 422, 'One of the people you chose can’t receive this request. Choose from the list.');
        return $ids;
    }

    /** The people a request was sent to who can still act; when none can, everyone on the list, so nothing gets stuck */
    public static function sent(?array $ids, string $list, ?int $not = null): array
    {
        $ok = self::ids(self::pool($list, $not));
        $live = array_values(array_filter(self::users($ids ?? []), fn ($u) => in_array((int) $u->id, $ok, true)));
        return $live ?: self::pool($list, $not);
    }

    public static function has(User $u, array $users): bool { return in_array((int) $u->id, self::ids($users), true); }

    /** Finance decisions belong to the Head of Finance. If there is none, or it is their own request, the people it was sent to decide. */
    public static function financeApprovers(?array $ids, int $requester): array
    {
        return self::financeHeads($requester) ?: self::sent($ids, 'fin', $requester);
    }

    /** Everyone in Finance who may see a request and carry it out (pay, issue): the people it was sent to, and the Head of Finance */
    public static function financePeople(?array $ids, int $requester): array
    {
        $out = [];
        foreach (array_merge(self::sent($ids, 'fin', $requester), self::financeHeads($requester)) as $u) $out[$u->id] = $u;
        return array_values($out);
    }

    /** Lists for the page. `heads` = departments the person heads, so the right head is ticked first. */
    public static function forPage(): array
    {
        $row = fn (User $u) => ['id' => (int) $u->id, 'n' => $u->name, 't' => $u->job_title ?: $u->roleLabel(),
            'heads' => array_values(array_filter(Access::memberOf($u), fn ($k) => Access::headsDept($u, $k)))];
        $out = [];
        foreach (['mgr', 'fin', 'it', 'hr'] as $l) $out[$l] = array_map($row, self::pool($l));
        $out['finHead'] = self::names(self::financeHeads());
        return $out;
    }
}

<?php

namespace App\Support;

use App\Models\DocumentLink;
use App\Models\User;

/**
 * Every access rule in Sabihub, in one place. The page hides what you can't use;
 * these checks are what actually stop it, on every request.
 */
class Access
{
    public const EXEC = ['ceo', 'coo', 'cso'];

    public static function isAdmin(User $u): bool { return in_array($u->role, ['admin', 'ceo', 'coo', 'cso'], true); }
    public static function isMgr(User $u): bool { return in_array($u->role, ['hod', 'ceo', 'coo', 'cso'], true); }
    public static function isPartner(User $u): bool { return $u->role === 'partner'; }
    public static function isIt(User $u): bool { return $u->role === 'admin'; }          // IT administrator runs the helpdesk

    /** Department keys the person belongs to (first = primary). CEO/COO/CSO always belong to their own office. */
    public static function memberOf(User $u): array
    {
        if (self::isPartner($u)) {
            return array_values((array) (($u->partner_access ?? [])['depts'] ?? []));
        }
        $u->loadMissing('departments');
        $keys = $u->departments->pluck('key')->all();
        if (in_array($u->role, self::EXEC, true) && ! in_array($u->role, $keys, true)) {
            array_unshift($keys, $u->role);
        }
        return array_values(array_unique($keys));
    }

    public static function primaryDept(User $u): ?string
    {
        if (in_array($u->role, self::EXEC, true)) return $u->role;
        return self::memberOf($u)[0] ?? null;
    }

    public static function inDept(User $u, string $key): bool { return in_array($key, self::memberOf($u), true); }
    public static function isHR(User $u): bool { return ! self::isPartner($u) && self::inDept($u, 'hr'); }
    public static function isFin(User $u): bool { return ! self::isPartner($u) && self::inDept($u, 'fin'); }

    /** Partners see only the features Admin ticked for them */
    public static function can(User $u, string $feature): bool
    {
        return ! self::isPartner($u) || ! empty(((($u->partner_access ?? [])['feat']) ?? [])[$feature]);
    }

    public static function canSeeDept(User $u, string $key): bool
    {
        return self::isPartner($u) ? self::inDept($u, $key) : true;    // all staff can open every department page
    }

    public static function canManageDept(User $u, string $key): bool
    {
        return in_array($u->role, ['ceo', 'coo', 'cso', 'hod'], true) && self::inDept($u, $key);
    }

    public static function canAddLink(User $u, string $key): bool
    {
        return ! self::isPartner($u) && self::inDept($u, $key);
    }

    /**
     * Who sees a document link:
     * CEO every document; COO every document except the CEO Office's; CEO/COO/CSO office documents stay with that office;
     * the department's managers see all of its links; "Whole department" links are open to staff;
     * "HOD only" stays with managers; "Named members" only with the people named.
     */
    public static function canSeeDoc(User $u, DocumentLink $d): bool
    {
        $key = $d->department->key;
        if (self::isPartner($u)) return self::inDept($u, $key) && $d->level === 'dept';
        if ($u->role === 'ceo') return true;
        if ($u->role === 'coo') return $key !== 'ceo';
        if (in_array($key, self::EXEC, true) && ! self::inDept($u, $key)) return false;
        if (self::canManageDept($u, $key)) return true;
        if ($d->level === 'dept') return true;
        if ($d->level === 'named') {
            $mine = [mb_strtolower($u->email), mb_strtolower($u->name), 'you'];
            foreach ((array) $d->people as $p) {
                if (in_array(mb_strtolower(trim((string) $p)), $mine, true)) return true;
            }
        }
        return (int) $d->created_by === (int) $u->id;
    }

    public static function canEditDoc(User $u, DocumentLink $d): bool
    {
        return self::canManageDept($u, $d->department->key) || ((int) $d->created_by === (int) $u->id && self::inDept($u, $d->department->key));
    }

    /**
     * Line manager: the one Admin set on the account; otherwise the head of the person's primary department;
     * for office staff, that office's executive; otherwise the COO (and the CEO for the COO).
     */
    public static function lineManager(User $req): ?User
    {
        if ($req->line_manager_id) {
            $m = User::where('id', $req->line_manager_id)->where('status', 'Active')->first();
            if ($m && $m->id !== $req->id) return $m;
        }
        $dept = self::primaryDept($req);
        if ($dept && in_array($dept, self::EXEC, true) && $req->role !== $dept) {
            $exec = User::where('role', $dept)->where('status', 'Active')->first();
            if ($exec) return $exec;
        }
        if ($dept && $req->role !== 'hod' && ! in_array($req->role, self::EXEC, true)) {
            $hod = User::where('role', 'hod')->where('status', 'Active')->where('id', '!=', $req->id)
                ->whereHas('departments', fn ($q) => $q->where('key', $dept))->first();
            if ($hod) return $hod;
        }
        $role = $req->role === 'coo' ? 'ceo' : 'coo';
        $top = User::where('role', $role)->where('status', 'Active')->where('id', '!=', $req->id)->first();
        return $top ?: User::where('role', 'ceo')->where('status', 'Active')->where('id', '!=', $req->id)->first();
    }

    /** Heads a department: an HOD who belongs to it, or the executive of the CEO, COO or CSO office */
    public static function headsDept(User $u, string $key): bool
    {
        return in_array($key, self::EXEC, true) ? $u->role === $key : $u->role === 'hod' && self::inDept($u, $key);
    }

    /** The active heads of a department, the approvers at the "Line manager" step of claims and payment requests */
    public static function deptHeads(?string $key): iterable
    {
        if (! $key) return [];
        if (in_array($key, self::EXEC, true)) return User::where('role', $key)->where('status', 'Active')->get();
        return User::where('role', 'hod')->where('status', 'Active')->whereHas('departments', fn ($q) => $q->where('key', $key))->get();
    }

    public static function isLineManagerOf(User $u, User $req): bool
    {
        if ($u->id === $req->id) return false;
        $m = self::lineManager($req);
        return ($m && $m->id === $u->id) || $u->role === 'ceo';
    }

    /** Who may publish content */
    public static function canEditContent(User $u, string $type): bool
    {
        if (self::isPartner($u)) return false;
        if (self::isAdmin($u)) return true;
        return match ($type) {
            'news' => self::inDept($u, 'bmc'),
            'events' => self::isHR($u) || self::inDept($u, 'bmc'),
            'guides' => $u->role === 'hod',
            'products' => self::inDept($u, 'cb'),
            default => false,
        };
    }

    public static function canManageInventory(User $u): bool { return self::isFin($u) || self::isIt($u); }
    public static function canManageAttendance(User $u): bool { return self::isHR($u) || self::isIt($u); }
}

<?php

namespace App\Support;

use App\Mail\RequestMail;
use App\Models\HubNotification;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Notifications in the bell, never sent to the person who caused them.
 * Every kind in EMAILED also goes to the person's email, with that reason in the footer. Kind "info" stays in the bell only.
 */
class Notify
{
    public const EMAILED = [
        'approve' => 'this is waiting for you',
        'hr' => 'this is waiting for HR',
        'sent' => 'this was sent to you',
        'result' => 'you made this request',
        'assigned' => 'this was assigned to you',
        'policy' => 'this policy applies to you',
        'news' => 'this announcement is for you',
    ];

    public static function users(iterable $users, string $title, string $body = '', string $href = '#/home', string $kind = 'info', ?User $actor = null, array $details = []): void
    {
        DB::transaction(function () use ($users, $title, $body, $href, $kind, $actor, $details) {     // one write for a whole-company alert
            $seen = [];
            foreach ($users as $u) {
                if (! $u || isset($seen[$u->id]) || ($actor && $u->id === $actor->id) || $u->status !== 'Active') continue;
                $seen[$u->id] = true;
                HubNotification::create(['user_id' => $u->id, 'title' => mb_substr($title, 0, 250), 'body' => mb_substr($body, 0, 250), 'href' => $href, 'kind' => $kind]);
                if (isset(self::EMAILED[$kind])) self::email($u, $title, $body, $href, $kind, $details ?: ($actor ? ['From' => $actor->name] : []));
            }
        });
    }

    private static function email(User $u, string $title, string $body, string $href, string $kind, array $details): void
    {
        if (! config('sabihub.email_alerts') || in_array($href, (array) config('sabihub.email_skip'), true)) return;
        if ($kind === 'news' && ! ($u->pref('settings', [])['ann'] ?? true)) return;      // Settings → Company and department announcements
        try {
            Mail::to($u->email)->queue(new RequestMail($u->firstName(), $title, $body, rtrim((string) config('app.url'), '/').'/'.$href, $details, self::EMAILED[$kind]));
        } catch (\Throwable $e) {
            report($e);      // the request itself is saved and shows in the bell, whatever happens to the email
        }
    }

    public static function user(?User $u, string $title, string $body = '', string $href = '#/home', string $kind = 'info', ?User $actor = null, array $details = []): void
    {
        if ($u) self::users([$u], $title, $body, $href, $kind, $actor, $details);
    }

    public static function role(string $role): Collection
    {
        return User::where('role', $role)->where('status', 'Active')->get();
    }

    /** All active staff, partners excluded */
    public static function staff(): Collection
    {
        return User::with('departments')->where('status', 'Active')->where('role', '!=', 'partner')->get();
    }

    public static function dept(string $key): Collection
    {
        return User::where('status', 'Active')->where('role', '!=', 'partner')
            ->whereHas('departments', fn ($q) => $q->where('key', $key))->get();
    }
}

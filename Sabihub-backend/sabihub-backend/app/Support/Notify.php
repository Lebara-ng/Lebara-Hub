<?php

namespace App\Support;

use App\Models\HubNotification;
use App\Models\User;
use Illuminate\Support\Collection;

/** In-app notifications (the bell). Never sent to the person who caused them. */
class Notify
{
    public static function users(iterable $users, string $title, string $body = '', string $href = '#/home', string $kind = 'info', ?User $actor = null): void
    {
        $seen = [];
        foreach ($users as $u) {
            if (! $u || isset($seen[$u->id]) || ($actor && $u->id === $actor->id) || $u->status !== 'Active') continue;
            $seen[$u->id] = true;
            HubNotification::create(['user_id' => $u->id, 'title' => mb_substr($title, 0, 250), 'body' => mb_substr($body, 0, 250), 'href' => $href, 'kind' => $kind]);
        }
    }

    public static function user(?User $u, string $title, string $body = '', string $href = '#/home', string $kind = 'info', ?User $actor = null): void
    {
        if ($u) self::users([$u], $title, $body, $href, $kind, $actor);
    }

    public static function role(string $role): Collection
    {
        return User::where('role', $role)->where('status', 'Active')->get();
    }

    public static function dept(string $key): Collection
    {
        return User::where('status', 'Active')->where('role', '!=', 'partner')
            ->whereHas('departments', fn ($q) => $q->where('key', $key))->get();
    }
}

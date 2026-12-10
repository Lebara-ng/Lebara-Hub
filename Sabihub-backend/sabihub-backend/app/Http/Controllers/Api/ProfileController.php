<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function update(Request $r)
    {
        $d = $r->validate(['phone' => ['nullable', 'string', 'max:40'], 'location' => ['nullable', 'string', 'max:120']]);
        $r->user()->update(['phone' => $d['phone'] ?? null, 'location' => $d['location'] ?? null]);
        return response()->json(['ok' => true]);
    }

    /** Personal preferences only: notification settings, start page, training progress, tracker draft */
    public function prefs(Request $r)
    {
        $d = $r->validate([
            'settings' => ['sometimes', 'array'],
            'settings.appr' => ['boolean'], 'settings.ann' => ['boolean'], 'settings.digest' => ['boolean'],
            'settings.start' => ['string', 'max:60', 'regex:/^#\/[a-z\/0-9-]*$/'],
            'train' => ['sometimes', 'array', 'max:20'], 'train.*' => ['integer', 'between:0,100'],
            'sheet' => ['sometimes', 'nullable', 'array'],
        ]);
        $u = $r->user();
        $u->forceFill(['preferences' => array_merge((array) $u->preferences, $d)])->save();
        return response()->json(['ok' => true]);
    }
}

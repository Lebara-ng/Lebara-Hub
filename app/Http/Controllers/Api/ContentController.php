<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Event;
use App\Models\Guide;
use App\Models\HubNotification;
use App\Models\NewsPost;
use App\Models\Product;
use App\Support\Access;
use App\Support\Notify;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** News, events, How-to guides, Product knowledge, RSVPs and the notification bell. */
class ContentController extends Controller
{
    private const MODELS = ['news' => NewsPost::class, 'events' => Event::class, 'guides' => Guide::class, 'products' => Product::class];

    private function rules(string $type): array
    {
        return match ($type) {
            'news' => ['category' => ['required', 'string', 'max:80'], 'title' => ['required', 'string', 'max:200'], 'body' => ['nullable', 'string'],
                'icon' => ['nullable', 'string', 'max:30'], 'tone' => ['nullable', Rule::in(['pink', 'sky', 'neutral'])], 'published_at' => ['nullable', 'date'], 'notify' => ['boolean']],
            'events' => ['title' => ['required', 'string', 'max:200'], 'starts_at' => ['nullable', 'date'], 'when_text' => ['nullable', 'string', 'max:120'],
                'location' => ['nullable', 'string', 'max:160'], 'host' => ['nullable', 'string', 'max:120'], 'description' => ['nullable', 'string']],
            'guides' => ['chip' => ['required', 'string', 'max:40'], 'title' => ['required', 'string', 'max:160'], 'summary' => ['nullable', 'string', 'max:160'],
                'icon' => ['nullable', 'string', 'max:30'], 'steps' => ['required', 'array', 'min:1'], 'steps.*' => ['string', 'max:500'], 'position' => ['nullable', 'integer'], 'published' => ['boolean']],
            'products' => ['chip' => ['required', 'string', 'max:40'], 'title' => ['required', 'string', 'max:160'], 'summary' => ['nullable', 'string', 'max:160'],
                'icon' => ['nullable', 'string', 'max:30'], 'body' => ['nullable', 'string'], 'position' => ['nullable', 'integer'], 'published' => ['boolean']],
        };
    }

    public function store(Request $r, string $type)
    {
        abort_unless(isset(self::MODELS[$type]), 404);
        abort_unless(Access::canEditContent($r->user(), $type), 403, 'You can’t publish this kind of content.');
        $data = $r->validate($this->rules($type));
        unset($data['notify']);
        if (in_array($type, ['guides', 'products'], true)) $data['slug'] = Str::slug($data['chip']).'-'.Str::lower(Str::random(4));
        if ($type === 'news') $data['published_at'] = $data['published_at'] ?? now();
        if (in_array($type, ['news', 'events'], true)) $data['created_by'] = $r->user()->id;
        $m = self::MODELS[$type]::create(array_filter($data, fn ($v) => $v !== null));
        if ($type === 'news' && $r->boolean('notify') && $m->published_at <= now()) $this->announce($m, $r->user());
        return response()->json(['ok' => true, 'id' => $m->id]);
    }

    /** Important announcement: a department's news goes to its members; Company, C-Suite, IT and HR news goes to all staff. */
    private function announce(NewsPost $n, $actor): void
    {
        $dept = in_array($n->category, ['Company', 'C-Suite', 'IT', 'HR'], true) ? null : Department::where('name', $n->category)->first();
        Notify::users($dept ? Notify::dept($dept->key) : Notify::staff(), 'Announcement: '.$n->title, Str::limit(trim((string) $n->body), 400), '#/news/'.$n->id, 'news', $actor,
            ['From' => $n->category, 'Published by' => $actor->name]);
    }

    public function update(Request $r, string $type, int $id)
    {
        abort_unless(isset(self::MODELS[$type]), 404);
        abort_unless(Access::canEditContent($r->user(), $type), 403, 'You can’t edit this kind of content.');
        $m = self::MODELS[$type]::findOrFail($id);
        $data = $r->validate($this->rules($type));
        unset($data['notify']);
        $m->update($data);
        return response()->json(['ok' => true]);
    }

    public function destroy(Request $r, string $type, int $id)
    {
        abort_unless(isset(self::MODELS[$type]), 404);
        abort_unless(Access::canEditContent($r->user(), $type), 403, 'You can’t remove this kind of content.');
        self::MODELS[$type]::findOrFail($id)->delete();
        return response()->json(['ok' => true]);
    }

    public function rsvp(Request $r, Event $event)
    {
        abort_unless(Access::can($r->user(), 'events'), 403);
        $going = $event->rsvps()->where('user_id', $r->user()->id)->exists();
        $going ? $event->rsvps()->detach($r->user()->id) : $event->rsvps()->attach($r->user()->id);
        return response()->json(['going' => ! $going]);
    }

    public function readNotification(Request $r, HubNotification $notification)
    {
        abort_unless($notification->user_id === $r->user()->id, 404);
        $notification->update(['read_at' => now()]);
        return response()->json(['ok' => true]);
    }

    public function readAll(Request $r)
    {
        HubNotification::where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['ok' => true]);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\DocumentLink;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Department document links. Files stay in SharePoint / OneDrive; Sabihub keeps the link and who may see it. */
class LinkController extends Controller
{
    private function rules(Department $d): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'url' => ['required', 'url:https,http', 'max:2048'],
            'category' => ['required', Rule::in((array) $d->categories)],
            'level' => ['required', Rule::in(['dept', 'hod', 'named'])],
            'people' => ['array', 'required_if:level,named'],
            'people.*' => ['string', 'max:190'],
        ];
    }

    private static function typeOf(string $cat): string
    {
        return preg_match('/polic|procedure|handbook/i', $cat) ? 'policy' : (preg_match('/report|template|dashboard|performance|minutes/i', $cat) ? 'report' : 'doc');
    }

    public function store(Request $r, string $dept)
    {
        $d = Department::where('key', $dept)->firstOrFail();
        abort_unless(Access::canAddLink($r->user(), $d->key), 403, 'You can only add links in your own departments.');
        $data = $r->validate($this->rules($d), ['url.url' => 'Paste a full link that starts with https://', 'people.required_if' => 'Name at least one member, or choose another access level.']);
        $link = DocumentLink::create($data + ['department_id' => $d->id, 'type' => self::typeOf($data['category']), 'created_by' => $r->user()->id,
            'people' => $data['level'] === 'named' ? array_values($data['people'] ?? []) : []]);
        return response()->json(['ok' => true, 'id' => $link->id]);
    }

    public function update(Request $r, DocumentLink $link)
    {
        $link->load('department');
        abort_unless(Access::canEditDoc($r->user(), $link), 403, 'Only the head of department (or the person who added it) can change this link.');
        $data = $r->validate($this->rules($link->department), ['url.url' => 'Paste a full link that starts with https://']);
        $link->update($data + ['type' => self::typeOf($data['category']), 'people' => $data['level'] === 'named' ? array_values($data['people'] ?? []) : []]);
        return response()->json(['ok' => true]);
    }

    public function destroy(Request $r, DocumentLink $link)
    {
        $link->load('department');
        abort_unless(Access::canEditDoc($r->user(), $link), 403, 'Only the head of department (or the person who added it) can remove this link.');
        $link->delete();
        return response()->json(['ok' => true]);
    }
}

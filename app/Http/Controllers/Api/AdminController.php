<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\MonthTag;
use App\Models\User;
use App\Support\Access;
use App\Models\Setting;
use App\Support\Notify;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Users & access — Admin, and the CEO, COO and CSO (who have admin privileges). */
class AdminController extends Controller
{
    private function guard(Request $r): User
    {
        abort_unless(Access::isAdmin($r->user()), 403, 'Only Admin and the CEO, COO and CSO can manage users and access.');
        return $r->user();
    }

    public function storeUser(Request $r) { $this->guard($r); return $this->saveUser($r, new User()); }

    public function updateUser(Request $r, User $user) { $this->guard($r); return $this->saveUser($r, $user); }

    private function saveUser(Request $r, User $user)
    {
        $labels = array_flip(User::ROLE_LABELS);   // "HOD" → hod
        $data = $r->validate([
            'employee_id' => ['nullable', 'string', 'max:40', Rule::unique('users', 'employee_id')->ignore($user->id)],
            'name' => ['required', 'string', 'max:120'],
            'email' => array_merge(AuthController::emailRule(), [Rule::unique('users', 'email')->ignore($user->id)]),
            'job_title' => ['nullable', 'string', 'max:120'],
            'role' => ['required', Rule::in(array_merge(array_keys(User::ROLE_LABELS), array_values(User::ROLE_LABELS)))],
            'status' => ['required', Rule::in(['Active', 'Suspended', 'Deactivated'])],
            'departments' => ['array'],
            'departments.*' => ['string'],
            'line_manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'photo' => ['nullable', 'string', 'max:3000000'],   // data URL from the page; '' removes the photo
        ], ['email.regex' => 'Enter their company email ending in @'.config('sabihub.email_domain').'.', 'email.unique' => 'Another account already uses that email.']);

        $role = $labels[$data['role']] ?? $data['role'];
        abort_if($user->exists && $user->id === $r->user()->id && $role !== $user->role, 422, 'You can’t change your own role.');
        abort_if($user->exists && $user->id === $r->user()->id && $data['status'] !== 'Active', 422, 'You can’t suspend or deactivate yourself.');

        $user->fill([
            'employee_id' => $data['employee_id'] ?: null,
            'name' => $data['name'],
            'email' => mb_strtolower(trim($data['email'])),
            'job_title' => $data['job_title'] ?? null,
            'role' => $role,
            'status' => $data['status'],
            'line_manager_id' => $data['line_manager_id'] ?? $user->line_manager_id,
        ])->save();

        if ($r->has('photo')) $this->savePhoto($user, (string) $r->input('photo'));

        // departments come as keys or names
        $ids = collect($data['departments'] ?? [])->map(fn ($v) => Department::where('key', $v)->orWhere('name', $v)->value('id'))->filter()->unique()->values();
        if ($role === 'partner') {
            $acc = (array) ($user->partner_access ?? []);
            $acc['depts'] = Department::whereIn('id', $ids)->pluck('key')->all();
            $acc['feat'] = $acc['feat'] ?? ['news' => true, 'events' => true];
            $user->forceFill(['partner_access' => $acc])->save();
            $user->departments()->detach();
        } else {
            $user->departments()->sync($ids->mapWithKeys(fn ($id, $i) => [$id => ['position' => $i]])->all());
        }

        return response()->json(['ok' => true, 'id' => $user->id]);
    }

    /** Staff photo: the page sends a small square JPEG (data URL). It is checked, re-encoded and kept on the files disk. */
    private function savePhoto(User $user, string $data): void
    {
        $disk = Storage::disk(config('sabihub.files_disk'));
        $old = $user->photo_path;
        if ($data === '') {
            $user->forceFill(['photo_path' => null])->save();
            if ($old) $disk->delete($old);
            return;
        }
        abort_unless(preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $data, $m), 422, 'Choose a JPG or PNG photo.');
        $bin = base64_decode($m[2], true);
        $info = $bin ? @getimagesizefromstring($bin) : false;
        abort_unless($info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && $info[0] <= 1024 && $info[1] <= 1024, 422, 'Choose a JPG or PNG photo.');
        if (function_exists('imagecreatefromstring') && ($img = @imagecreatefromstring($bin))) {   // re-encode: drops anything hidden in the file
            ob_start(); imagejpeg($img, null, 85); $bin = ob_get_clean(); imagedestroy($img);
        }
        $path = 'staff-photos/'.$user->id.'-'.bin2hex(random_bytes(6)).'.jpg';
        $disk->put($path, $bin);
        $user->forceFill(['photo_path' => $path])->save();
        if ($old && $old !== $path) $disk->delete($old);
    }

    /** Copy set-up link: a new one-time link. The person creates their own password with it. */
    public function setupLink(Request $r, User $user)
    {
        $this->guard($r);
        abort_if($user->status !== 'Active', 422, 'Activate the account before sending a set-up link.');
        return response()->json(['url' => AuthController::issueSetupLink($user), 'expires_hours' => config('sabihub.setup_link_hours')]);
    }

    /** Reset password: the old password stops working at once; send the new link to the person. */
    public function resetPassword(Request $r, User $user)
    {
        $this->guard($r);
        $user->forceFill(['password' => null, 'password_set_at' => null, 'reset_requested_at' => null, 'remember_token' => null])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();   // signs them out everywhere
        return response()->json(['url' => AuthController::issueSetupLink($user), 'self' => $user->id === $r->user()->id]);
    }

    public function partnerAccess(Request $r, User $user)
    {
        $this->guard($r);
        abort_unless($user->role === 'partner', 422, 'This account is not a partner.');
        $data = $r->validate(['depts' => ['array'], 'depts.*' => ['string', 'exists:departments,key'], 'feat' => ['array']]);
        $allowed = ['docreq', 'news', 'events', 'directory', 'it', 'resources', 'policies', 'forms'];
        $feat = collect($data['feat'] ?? [])->only($allowed)->map(fn ($v) => (bool) $v)->all();
        $user->forceFill(['partner_access' => ['depts' => array_values($data['depts'] ?? []), 'feat' => $feat]])->save();
        return response()->json(['ok' => true]);
    }

    public function saveMonthTag(Request $r)
    {
        $this->guard($r);
        $d = $r->validate(['year' => ['required', 'integer', 'between:2020,2100'], 'month' => ['required', 'integer', 'between:0,11'],
            'tag' => ['required', 'string', 'max:80'], 'note' => ['nullable', 'string', 'max:200']]);
        MonthTag::updateOrCreate(['year' => $d['year'], 'month' => $d['month']], ['tag' => $d['tag'], 'note' => $d['note'] ?? null]);
        return response()->json(['ok' => true]);
    }

    public function clearMonthTag(Request $r, int $year, int $month)
    {
        $this->guard($r);
        MonthTag::where(['year' => $year, 'month' => $month])->delete();
        return response()->json(['ok' => true]);
    }

    /** Who receives Finance requests and IT tickets */
    public function teams(Request $r)
    {
        $this->guard($r);
        $d = $r->validate(['finance' => ['required', 'array', 'min:2', 'max:50'], 'it' => ['required', 'array', 'min:1', 'max:50']],
            ['finance.required' => 'Choose at least two people for the Finance team.', 'finance.min' => 'Choose at least two people for the Finance team.', 'it.required' => 'Choose at least one person for the IT team.']);
        $c = self::teamChoices();
        foreach (['finance' => 'Finance', 'it' => 'IT'] as $k => $name) {
            $ids = array_values(array_unique(array_map('intval', $d[$k])));
            abort_if(array_diff($ids, array_column($c[$k], 'id')), 422, "Someone you chose can’t be on the {$name} team.");
            Setting::putValue($k.'_team', $ids);
        }
        return response()->json(['ok' => true]);
    }

    /** Finance: active Finance staff except the Head, who always gets Finance requests. IT: any active member of staff. */
    public static function teamChoices(): array
    {
        $fin = $it = [];
        foreach (Notify::staff() as $u) {
            $row = ['id' => (int) $u->id, 'n' => $u->name, 't' => $u->job_title ?: $u->roleLabel()];
            $it[] = $row;
            if (Access::isFin($u) && ! Access::headsDept($u, 'fin')) $fin[] = $row;
        }
        return ['finance' => $fin, 'it' => $it, 'financeOn' => array_map('intval', (array) Setting::getValue('finance_team', [])), 'itOn' => array_map('intval', (array) Setting::getValue('it_team', []))];
    }
}

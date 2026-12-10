<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Access;
use App\Support\Notify;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Accounts: Admin creates every account and sends the person a one-time set-up link.
 * The person opens it and creates their own password. Forgotten password → they ask Admin → Admin resets it
 * (old password stops working) and sends a new set-up link.
 */
class AuthController extends Controller
{
    public static function emailRule(): array
    {
        $domain = preg_quote(config('sabihub.email_domain'), '/');
        return ['required', 'email', 'max:190', 'regex:/@'.$domain.'$/i'];
    }

    public static function passwordRule(): Password
    {
        return Password::min(8)->mixedCase()->numbers();   // 8+ characters, a capital, a small letter and a number
    }

    /** Issue a fresh one-time set-up link for a person. Returns the full URL to send them. */
    public static function issueSetupLink(User $user): string
    {
        $token = Str::random(48);
        $user->forceFill([
            'setup_token_hash' => hash('sha256', $token),
            'setup_token_expires_at' => now()->addHours(config('sabihub.setup_link_hours')),
        ])->save();
        return rtrim(config('app.url'), '/').'/#/setpw/'.rawurlencode($user->email).'/'.$token;
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => self::emailRule(), 'password' => ['required', 'string'], 'remember' => ['boolean']],
            ['email.regex' => 'Enter your company email ending in @'.config('sabihub.email_domain').'.']);
        $email = mb_strtolower(trim($data['email']));
        $key = 'login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, config('sabihub.login_attempts'))) {
            $s = RateLimiter::availableIn($key);
            return response()->json(['message' => "Too many wrong attempts. Try again in {$s} seconds, or ask Admin to reset your password."], 429);
        }

        $user = User::where('email', $email)->first();
        if ($user && ! $user->password) {
            return response()->json(['message' => 'You haven’t created your password yet. Open the set-up link Admin sent you.'], 422);
        }
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, config('sabihub.login_lock_seconds'));
            $left = RateLimiter::remaining($key, config('sabihub.login_attempts'));
            return response()->json(['message' => $left > 0
                ? "Email or password is wrong. {$left} attempt".($left === 1 ? '' : 's')." left before a 1-minute lock."
                : 'Too many wrong attempts. Your account is locked for 1 minute.'], 422);
        }
        if ($user->status !== 'Active') {
            return response()->json(['message' => 'Your account is '.strtolower($user->status).'. Contact Admin.'], 403);
        }

        RateLimiter::clear($key);
        Auth::guard('web')->login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        return response()->json(['ok' => true, 'email' => $user->email]);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['ok' => true]);
    }

    /** Check a set-up link before showing the form */
    public function checkSetup(Request $request)
    {
        $user = $this->userForToken((string) $request->query('email'), (string) $request->query('token'));
        if (! $user) return response()->json(['valid' => false, 'message' => 'This set-up link isn’t valid or has expired. Ask Admin to send you a new one.'], 404);
        return response()->json(['valid' => true, 'email' => $user->email, 'first_name' => $user->firstName()]);
    }

    public function completeSetup(Request $request)
    {
        $data = $request->validate([
            'email' => self::emailRule(),
            'token' => ['required', 'string'],
            'password' => ['required', 'confirmed', self::passwordRule()],
        ], ['password.confirmed' => 'The two passwords do not match.']);

        $user = $this->userForToken($data['email'], $data['token']);
        if (! $user) return response()->json(['message' => 'This set-up link isn’t valid or has expired. Ask Admin to send you a new one.'], 422);
        if ($user->status !== 'Active') return response()->json(['message' => 'Your account is '.strtolower($user->status).'. Contact Admin.'], 403);

        $user->forceFill([
            'password' => $data['password'],            // hashed by the model cast
            'password_set_at' => now(),
            'setup_token_hash' => null,
            'setup_token_expires_at' => null,
            'reset_requested_at' => null,
        ])->save();

        Auth::guard('web')->login($user, true);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        return response()->json(['ok' => true, 'email' => $user->email]);
    }

    /** "Forgot password?" — tells Admin. Always answers the same, so it can't be used to find out who has an account. */
    public function requestReset(Request $request)
    {
        $data = $request->validate(['email' => self::emailRule()]);
        $key = 'reset:'.$request->ip();
        if (! RateLimiter::tooManyAttempts($key, 10)) {
            RateLimiter::hit($key, 3600);
            $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
            if ($user && $user->status === 'Active') {
                $user->forceFill(['reset_requested_at' => now()])->save();
                $admins = User::whereIn('role', ['admin', 'ceo', 'coo', 'cso'])->where('status', 'Active')->get();
                Notify::users($admins->where('role', 'admin')->isNotEmpty() ? $admins->where('role', 'admin') : $admins,
                    'Password reset requested', $user->email, '#/admin', 'approve');
            }
        }
        return response()->json(['ok' => true]);
    }

    public function changePassword(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', self::passwordRule()],
        ], ['password.confirmed' => 'The new passwords do not match.']);
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'Your current password is wrong.'], 422);
        }
        $user->forceFill(['password' => $data['password'], 'password_set_at' => now()])->save();
        return response()->json(['ok' => true]);
    }

    private function userForToken(string $email, string $token): ?User
    {
        if ($email === '' || $token === '') return null;
        $user = User::where('email', mb_strtolower(trim($email)))->first();
        if (! $user || ! $user->setup_token_hash || ! $user->setup_token_expires_at || $user->setup_token_expires_at->isPast()) return null;
        return hash_equals($user->setup_token_hash, hash('sha256', $token)) ? $user : null;
    }
}

<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\AuthController;
use App\Models\Department;
use App\Models\User;
use Illuminate\Console\Command;

/** First-time set-up: creates the first Admin and prints their set-up link. (The page no longer has an open "create Admin" link.) */
class MakeAdmin extends Command
{
    protected $signature = 'sabihub:admin {email} {name} {--employee-id=}';
    protected $description = 'Create (or re-issue) an Admin account and print its one-time set-up link';

    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        $domain = config('sabihub.email_domain');
        if (! preg_match('/^[^@\s]+@'.preg_quote($domain, '/').'$/i', $email)) {
            $this->error("Use a company email ending in @{$domain}.");
            return self::FAILURE;
        }
        $user = User::firstOrNew(['email' => $email]);
        $user->fill(['name' => $this->argument('name'), 'role' => 'admin', 'status' => 'Active', 'job_title' => $user->job_title ?: 'IT Administrator',
            'employee_id' => $this->option('employee-id') ?: $user->employee_id])->save();
        if ($adm = Department::where('key', 'adm')->first()) $user->departments()->syncWithoutDetaching([$adm->id => ['position' => 0]]);
        $this->info('Admin ready: '.$user->email);
        $this->line('Send this one-time set-up link (valid '.config('sabihub.setup_link_hours').' hours):');
        $this->line(AuthController::issueSetupLink($user));
        return self::SUCCESS;
    }
}

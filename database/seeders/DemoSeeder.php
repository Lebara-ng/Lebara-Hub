<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * TEST ONLY — never run on the live server.
 * Creates one account per role so you can try every approval route. All share the password in DEMO_PASSWORD.
 *   php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command->error('DemoSeeder is blocked in production.');
            return;
        }
        $pw = env('DEMO_PASSWORD', 'Sabihub2026');
        $people = [
            ['demo.admin', 'Demo Admin', 'IT Administrator', 'admin', ['adm']],
            ['demo.ceo', 'Demo CEO', 'Chief Executive Officer', 'ceo', ['ceo']],
            ['demo.coo', 'Demo COO', 'Chief Operating Officer', 'coo', ['coo']],
            ['demo.cso', 'Demo CSO', 'Chief Strategy Officer', 'cso', ['cso']],
            ['demo.hod.bi', 'Demo Head of BI', 'Head of Commercial Planning & BI', 'hod', ['cpbi']],
            ['demo.staff.bi', 'Demo BI Analyst', 'Data Analyst', 'staff', ['cpbi']],
            ['demo.hr', 'Demo HR Officer', 'HR Officer', 'staff', ['hr']],
            ['demo.finance', 'Demo Accountant', 'Accountant', 'staff', ['fin']],
            ['demo.hod.finance', 'Demo Head of Finance', 'Head of Finance', 'hod', ['fin']],
            ['demo.finance2', 'Demo Finance Officer', 'Finance Officer', 'staff', ['fin']],
            ['demo.finance3', 'Demo Finance Trainee', 'Finance Trainee (not on the request team)', 'staff', ['fin']],
            ['demo.it', 'Demo IT Officer', 'IT Support Officer', 'staff', ['bss']],
            ['demo.brand', 'Demo Brand Officer', 'Brand Officer', 'staff', ['bmc']],
            ['demo.coo.office', 'Demo COO Office Analyst', 'Operations Analyst', 'staff', ['coo']],
        ];
        foreach ($people as $i => [$local, $name, $title, $role, $depts]) {
            $u = User::updateOrCreate(['email' => $local.'@'.config('sabihub.email_domain')], [
                'employee_id' => 'DEMO-'.strtoupper(substr($local, 5)), 'name' => $name, 'job_title' => $title, 'role' => $role,
                'status' => 'Active', 'password' => $pw, 'password_set_at' => now(),
            ]);
            $u->departments()->sync(Department::whereIn('key', $depts)->pluck('id')->mapWithKeys(fn ($id, $k) => [$id => ['position' => $k]])->all());
        }
        $id = fn (string $x) => User::where('email', $x.'@'.config('sabihub.email_domain'))->value('id');
        Setting::putValue('finance_team', [$id('demo.finance'), $id('demo.finance2')]);
        Setting::putValue('it_team', [$id('demo.admin'), $id('demo.it')]);
        $this->command->info('Demo accounts ready (password: '.$pw.'). Delete them before going live.');
    }
}

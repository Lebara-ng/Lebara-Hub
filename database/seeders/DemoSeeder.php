<?php

namespace Database\Seeders;

use App\Models\Department;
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
            ['demo.brand', 'Demo Brand Officer', 'Brand Officer', 'staff', ['bmc']],
            ['demo.coo.office', 'Demo COO Office Analyst', 'Operations Analyst', 'staff', ['coo']],
        ];
        foreach ($people as $i => [$local, $name, $title, $role, $depts]) {
            $u = User::updateOrCreate(['email' => $local.'@'.config('sabihub.email_domain')], [
                'employee_id' => 'DEMO-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT), 'name' => $name, 'job_title' => $title, 'role' => $role,
                'status' => 'Active', 'password' => $pw, 'password_set_at' => now(),
            ]);
            $u->departments()->sync(Department::whereIn('key', $depts)->pluck('id')->mapWithKeys(fn ($id, $k) => [$id => ['position' => $k]])->all());
        }
        $this->command->info('Demo accounts ready (password: '.$pw.'). Delete them before going live.');
    }
}

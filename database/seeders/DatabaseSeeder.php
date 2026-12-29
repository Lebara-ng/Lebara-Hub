<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Guide;
use App\Models\MonthTag;
use App\Models\NewsPost;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Database\Seeder;

/** Departments, categories and starter content exactly as the Sabihub page defines them. Safe to run more than once. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $depts = [
            ['ceo', 'CEO Office', 'CEO', 'case', 'lead', 'Chief Executive Officer', ['Executive reports', 'Company strategy', 'Board documents']],
            ['coo', 'COO Office', 'COO', 'case', 'lead', 'Chief Operating Officer', ['Operations reports', 'Operational procedures', 'Service performance']],
            ['cso', 'CSO Office', 'CSO', 'case', 'lead', 'Chief Strategy Officer', ['Strategy documents', 'Strategic plans', 'Business performance']],
            ['cpbi', 'Commercial Planning & BI', null, 'chart', 'dept', 'Head of Commercial Planning & BI', ['Dashboards', 'KPI reports', 'Revenue reports', 'Analytics']],
            ['cx', 'Customer Experience', null, 'headset', 'dept', 'Head of Customer Experience', ['Complaints reports', 'Customer feedback', 'CX procedures']],
            ['bss', 'BSS (Business Support Systems)', null, 'server', 'dept', 'Head of BSS', ['BSS systems & architecture', 'Billing & rating', 'CRM & provisioning procedures', 'Change requests']],
            ['cb', 'Consumer Business', 'Consumer Business', 'bag', 'lead', 'Head of Consumer Business', ['Product documents', 'Pricing', 'Sales reports', 'Product updates']],
            ['sd', 'Sales & Distribution', null, 'truck', 'dept', 'Head of Sales & Distribution', ['Sales reports', 'Dealer & distribution network', 'SIM & airtime stock', 'Sales targets']],
            ['bmc', 'Brand, Marketing & Communications', null, 'megaphone', 'dept', 'Head of Brand, Marketing & Communications', ['Brand guidelines & assets', 'Campaign plans', 'Media & PR', 'Marketing reports']],
            ['pmo', 'Project Management Office', null, 'board', 'dept', 'Head of PMO', ['Project plans', 'Project status reports', 'Meeting minutes']],
            ['hr', 'HR', null, 'person', 'dept', 'Head of HR', ['Employee handbook', 'HR policies', 'Staff records', 'Recruitment documents']],
            ['pi', 'Partnership & Innovation', null, 'link', 'dept', 'Head of Partnership & Innovation', ['Partnership agreements', 'Proposals', 'Innovation projects']],
            ['fin', 'Finance', null, 'card', 'dept', 'Head of Finance', ['Financial reports', 'Finance policies', 'Budgets', 'Approved templates']],
            ['comp', 'Compliance', null, 'shield', 'dept', 'Head of Compliance', ['Compliance policies', 'Audit documents', 'Regulatory filings']],
            ['adm', 'Admin', null, 'gear', 'dept', 'Head of Admin', ['Facilities & office management', 'Admin policies & procedures', 'Vendor & service contracts', 'Travel & logistics']],
        ];
        foreach ($depts as $i => [$key, $name, $nav, $icon, $grp, $head, $cats]) {
            Department::updateOrCreate(['key' => $key], ['name' => $name, 'nav' => $nav, 'icon' => $icon, 'grp' => $grp, 'head_title' => $head, 'categories' => $cats, 'position' => $i]);
        }

        // Placeholder How-to guides and products: replace the steps / details with approved content before launch
        $guides = [
            ['sim', 'Activate SIM / eSIM', 'Activate a customer’s SIM or eSIM', 'Step-by-step · 5 min', 'sim'],
            ['port', 'Port to 0724', 'Port a number to 0724', 'Step-by-step · 4 min', 'swap'],
            ['kyc', 'Customer KYC', 'Complete customer KYC', 'Step-by-step · 3 min', 'shield'],
            ['claim', 'Expense claim', 'Submit an expense claim', 'Staff process · 2 min', 'receipt'],
        ];
        foreach ($guides as $i => [$slug, $chip, $title, $sum, $icon]) {
            Guide::firstOrCreate(['slug' => $slug], ['chip' => $chip, 'title' => $title, 'summary' => $sum, 'icon' => $icon, 'steps' => ['[Step 1]', '[Step 2]', '[Step 3]'], 'position' => $i]);
        }
        $products = [
            ['bundles', '[Bundles & plans]', '[Bundles & plans]', 'Prices, validity, how to buy', 'box'],
            ['esim', 'eSIM', 'eSIM', 'Who can use it, set-up, FAQs', 'sim'],
            ['app', 'MyLebaraNG', 'MyLebaraNG app', 'Features and self-service', 'spark'],
            ['play', 'LebaraPlay', 'LebaraPlay', 'What it is, how to subscribe', 'play'],
            ['global', 'Sabi Global', 'Sabi Global (travel eSIM)', 'Coverage and pricing', 'globe'],
        ];
        foreach ($products as $i => [$slug, $chip, $title, $sum, $icon]) {
            Product::firstOrCreate(['slug' => $slug], ['chip' => $chip, 'title' => $title, 'summary' => $sum, 'icon' => $icon, 'body' => '[Product details approved by the product team]', 'position' => $i]);
        }

        NewsPost::firstOrCreate(['title' => 'Welcome to Sabihub'], ['category' => 'Company', 'icon' => 'news', 'tone' => 'sky', 'published_at' => now(),
            'body' => 'Sabihub is our new staff intranet: news, events, department document links, leave, expense claims, IT help and more, in one place.']);

        foreach (['2026-10' => 'Month of Secret Santa', '2026-11' => 'Month of Secret Santa'] as $k => $tag) {
            [$y, $m] = explode('-', $k);
            MonthTag::firstOrCreate(['year' => (int) $y, 'month' => (int) $m], ['tag' => $tag]);
        }

        if (! Setting::find('work_start')) Setting::putValue('work_start', '09:00');
        if (! Setting::find('office_ips')) Setting::putValue('office_ips', '');
        if (! Setting::find('it_agents')) Setting::putValue('it_agents', ['[IT Lead]', '[IT Support Officer 1]', '[IT Support Officer 2]']);
    }
}

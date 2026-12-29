<?php

return [
    // Only company emails can hold an account
    'email_domain' => env('SABIHUB_EMAIL_DOMAIN', 'lebara.ng'),

    // How long a set-up / reset link stays valid
    'setup_link_hours' => (int) env('SABIHUB_SETUP_LINK_HOURS', 72),

    // Wrong passwords allowed before a 1-minute lock (matches the sign-in page)
    'login_attempts' => 5,
    'login_lock_seconds' => 60,

    // IT Helpdesk support hours (WAT) and SLA, in minutes of the SLA clock (same table as the IT Helpdesk page)
    'support_hours' => ['start' => 8, 'end' => 18],
    'sla' => [
        'Urgent' => ['resp' => 15,  'res' => 240,  'esc' => 60,   'all_day' => true],
        'High'   => ['resp' => 60,  'res' => 480,  'esc' => 240,  'all_day' => false],
        'Medium' => ['resp' => 240, 'res' => 1200, 'esc' => 600,  'all_day' => false],
        'Low'    => ['resp' => 600, 'res' => 3000, 'esc' => 1800, 'all_day' => false],
    ],

    // Email the person a request is waiting for. Set the mail server with MAIL_* in .env.
    'email_alerts' => (bool) env('SABIHUB_EMAIL_ALERTS', true),
    // Pages whose alerts stay in the bell only: managers would get one email per person, every day
    'email_skip' => ['#/tracker/approve'],

    // Receipts, ticket attachments and tracker files are kept on this disk (private, never public)
    'files_disk' => env('SABIHUB_FILES_DISK', 'local'),
    'max_upload_kb' => 10240,
];

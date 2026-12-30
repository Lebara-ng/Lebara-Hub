<?php

namespace App\Console\Commands;

use App\Mail\RequestMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Sends one email straight away, so IT can see at once whether the mail settings work. */
class MailTest extends Command
{
    protected $signature = 'sabihub:mail-test {email}';
    protected $description = 'Send a test email now and show any error';

    public function handle(): int
    {
        try {
            Mail::to($this->argument('email'))->sendNow(new RequestMail('there', 'Test email from Sabihub', 'If you can read this, request emails are working.', rtrim(config('app.url'), '/').'/#/home'));
        } catch (\Throwable $e) {
            $this->error('Not sent: '.$e->getMessage());
            return self::FAILURE;
        }
        $this->info(config('mail.default') === 'log' ? 'MAIL_MAILER is "log": the email was written to storage/logs/laravel.log, not sent.' : 'Sent. Check the inbox, and the junk folder.');
        return self::SUCCESS;
    }
}

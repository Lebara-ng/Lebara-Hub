<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Every Sabihub alert email. Queued, so a slow or failing mail server never blocks the person submitting the request. */
class RequestMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 5;

    /** @param array<string,string> $details label => value */
    public function __construct(public string $firstName, public string $heading, public string $line, public string $link, public array $details = [], public string $why = 'this is waiting for you')
    {
    }

    public function backoff(): array { return [60, 300, 900, 3600]; }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Sabihub: '.trim(preg_replace('/\s+/', ' ', $this->heading)));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.request', with: ['plain' => $this->plainBody()], htmlString: $this->htmlBody());
    }

    public function plainBody(): string
    {
        $rows = implode("\n", array_map(fn ($k, $v) => "$k: $v", array_keys($this->details), $this->details));
        return "Hello {$this->firstName},\n\n{$this->heading}\n{$this->line}\n".($rows ? "\n$rows\n" : '')
            ."\nOpen it in Sabihub: {$this->link}\n\nSabihub sends this automatically because {$this->why}. Please don't reply to this email.";
    }

    public function htmlBody(): string
    {
        $rows = '';
        foreach ($this->details as $k => $v) {
            $rows .= '<tr><td style="padding:6px 16px 6px 0;color:#5A6072;vertical-align:top">'.e($k).'</td><td style="padding:6px 0;font-weight:600">'.e($v).'</td></tr>';
        }
        return '<!doctype html><html><body style="margin:0;background:#F3F5FB;padding:24px 12px;font-family:Inter,Segoe UI,Arial,sans-serif;font-size:15px;line-height:1.5;color:#12153A">'
            .'<div style="max-width:560px;margin:0 auto;background:#FFFFFF;border-radius:12px;border-top:6px solid #242EE0;padding:28px">'
            .'<p style="margin:0 0 16px;font-weight:700;color:#242EE0">Sabihub</p>'
            .'<p style="margin:0 0 12px">Hello '.e($this->firstName).',</p>'
            .'<h1 style="margin:0 0 6px;font-size:20px;line-height:1.3">'.e($this->heading).'</h1><p style="margin:0 0 16px;color:#3B4166">'.e($this->line).'</p>'
            .($rows ? '<table role="presentation" style="border-collapse:collapse;font-size:14px;margin:0 0 20px">'.$rows.'</table>' : '')
            .'<p style="margin:0 0 20px"><a href="'.e($this->link).'" style="display:inline-block;background:#242EE0;color:#FFFFFF;text-decoration:none;font-weight:600;padding:12px 20px;border-radius:8px">Open in Sabihub</a></p>'
            .'<p style="margin:0;font-size:12px;color:#5A6072">Sabihub sends this automatically because '.e($this->why).'. Please don’t reply to this email.</p>'
            .'</div></body></html>';
    }
}

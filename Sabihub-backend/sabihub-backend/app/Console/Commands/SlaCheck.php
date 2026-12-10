<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\User;
use App\Support\Notify;
use App\Support\Sla;
use Illuminate\Console\Command;

/** Tells IT admin when an open ticket passes its escalation point (Urgent 1 h, High 4 working h, Medium 1 working day, Low 3 working days). */
class SlaCheck extends Command
{
    protected $signature = 'sabihub:sla-check';
    protected $description = 'Notify IT admin about tickets that need escalating';

    public function handle(): int
    {
        $it = User::where('role', 'admin')->where('status', 'Active')->get();
        $n = 0;
        Ticket::whereNotIn('status', ['done', 'esc', 'wait'])->whereNull('escalation_notified_at')->each(function (Ticket $t) use ($it, &$n) {
            if (! Sla::needsEscalation($t)) return;
            Notify::users($it, "Escalate ticket #{$t->ref} to the IT lead", $t->subject.' · '.$t->priority, '#/it', 'approve');
            $t->update(['escalation_notified_at' => now()]);
            $n++;
        });
        $this->info("{$n} ticket(s) flagged.");
        return self::SUCCESS;
    }
}

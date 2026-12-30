<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['first_response_at' => 'datetime', 'closed_at' => 'datetime', 'pause_started_at' => 'datetime', 'escalation_notified_at' => 'datetime', 'paused_minutes' => 'float', 'sent_to' => 'array'];

    public function user() { return $this->belongsTo(User::class); }
}

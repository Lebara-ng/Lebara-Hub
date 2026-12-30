<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'sent_to' => 'array'];

    public function user() { return $this->belongsTo(User::class); }
    public function approvals() { return $this->morphMany(Approval::class, 'approvable'); }
}

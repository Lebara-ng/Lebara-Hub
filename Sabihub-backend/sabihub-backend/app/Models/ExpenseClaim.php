<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseClaim extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['total' => 'float'];

    public function user() { return $this->belongsTo(User::class); }
    public function department() { return $this->belongsTo(Department::class); }
    public function lines() { return $this->hasMany(ExpenseLine::class); }
    public function approvals() { return $this->morphMany(Approval::class, 'approvable'); }
}

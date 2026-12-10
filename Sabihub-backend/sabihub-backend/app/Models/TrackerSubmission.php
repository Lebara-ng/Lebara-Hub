<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrackerSubmission extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'rows' => 'array', 'mgr_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class); }
    public function comments() { return $this->hasMany(TrackerComment::class); }
    public function manager() { return $this->belongsTo(User::class, 'mgr_by'); }
}

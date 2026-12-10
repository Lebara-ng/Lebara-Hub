<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['starts_at' => 'datetime'];

    public function rsvps() { return $this->belongsToMany(User::class, 'event_rsvps')->withTimestamps(); }
}

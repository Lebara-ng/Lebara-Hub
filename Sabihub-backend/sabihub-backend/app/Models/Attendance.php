<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Attendance extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'clock_in' => 'datetime', 'clock_out' => 'datetime', 'late' => 'boolean'];

    public function user() { return $this->belongsTo(User::class); }
}

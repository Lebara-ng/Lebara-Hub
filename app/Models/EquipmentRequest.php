<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EquipmentRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['needed_by' => 'date', 'sent_to' => 'array'];

    public function user() { return $this->belongsTo(User::class); }
}

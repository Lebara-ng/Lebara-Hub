<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['categories' => 'array'];

    public function users() { return $this->belongsToMany(User::class)->withPivot('position'); }
    public function links() { return $this->hasMany(DocumentLink::class); }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['spent_on' => 'date', 'amount' => 'float'];

    public function claim() { return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id'); }
}

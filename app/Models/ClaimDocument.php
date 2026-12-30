<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A file on a payment request. slot: inv = invoice, agr = agreement, sup = supporting document */
class ClaimDocument extends Model
{
    protected $guarded = ['id'];

    public function claim() { return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id'); }
}

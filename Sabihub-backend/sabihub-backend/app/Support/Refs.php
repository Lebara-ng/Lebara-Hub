<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/** Human references: EX-0001, COO-0001, IT-0001, HR-EQ-0001, FE-0001, IR-0001, INV-0001 */
class Refs
{
    public static function assign(Model $m, string $prefix, string $column = 'ref'): Model
    {
        $m->{$column} = $prefix.'-'.str_pad((string) $m->id, 4, '0', STR_PAD_LEFT);
        $m->save();
        return $m;
    }
}

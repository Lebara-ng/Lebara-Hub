<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Simple key/value settings: office_ips, work_start, finance_team, it_team */
class Setting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['value' => 'array'];

    public static function getValue(string $key, $default = null)
    {
        $row = static::find($key);
        return $row ? ($row->value['v'] ?? $default) : $default;
    }

    public static function putValue(string $key, $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => ['v' => $value]]);
    }
}

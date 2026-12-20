<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsSetting extends Model
{
    protected $table = 'hs_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['value' => 'array', 'updated_by' => 'int'];

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::query()->find($key);

        return $row ? $row->value : $default;
    }

    public static function put(string $key, mixed $value, ?int $by = null): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by]);
    }
}

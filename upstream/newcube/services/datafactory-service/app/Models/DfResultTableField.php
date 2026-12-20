<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfResultTableField extends Model
{
    protected $table = 'df_result_table_fields';

    protected $guarded = [];

    protected $casts = [
        'is_nullable' => 'boolean',
        'is_primary_key' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

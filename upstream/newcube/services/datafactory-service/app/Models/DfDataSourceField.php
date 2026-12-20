<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfDataSourceField extends Model
{
    protected $table = 'df_data_source_fields';

    protected $guarded = [];

    protected $casts = [
        'is_nullable' => 'boolean',
        'is_primary_key' => 'boolean',
        'is_partition_key' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfDataSourceObject extends Model
{
    protected $table = 'df_data_source_objects';

    protected $guarded = [];

    protected $casts = [
        'primary_key_json' => 'array',
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

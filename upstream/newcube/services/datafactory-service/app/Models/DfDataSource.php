<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfDataSource extends Model
{
    protected $table = 'df_data_sources';

    protected $guarded = [];

    protected $casts = [
        'config_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

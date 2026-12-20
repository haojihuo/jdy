<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfResultTable extends Model
{
    protected $table = 'df_result_tables';

    protected $guarded = [];

    protected $casts = [
        'last_update_time' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFileImportColumn extends Model
{
    protected $table = 'df_file_import_columns';

    protected $guarded = [];

    protected $casts = [
        'sample_values_json' => 'array',
        'stats_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}


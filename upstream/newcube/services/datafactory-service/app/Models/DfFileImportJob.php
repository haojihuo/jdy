<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DfFileImportJob extends Model
{
    protected $table = 'df_file_import_jobs';

    protected $guarded = [];

    protected $casts = [
        'sample_rows_json' => 'array',
        'preview_layout_json' => 'array',
        'parsed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}


<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsVersion extends Model
{
    protected $table = 'hs_versions';

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int', 'run_id' => 'int', 'version' => 'int', 'files_count' => 'int', 'deployment_id' => 'int', 'created_by' => 'int',
        'reports' => 'array',
    ];
}

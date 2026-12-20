<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BridgeDeptMap extends Model
{
    protected $table = 'bridge_dept_map';

    protected $guarded = [];

    protected $casts = [
        'company_id' => 'integer',
        'jdy_dept_id' => 'integer',
    ];
}

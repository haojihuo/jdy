<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 事件，自增编号就是游标 */
class CubeEvent extends Model
{
    protected $table = 'ai_cube_events';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'company_id' => 'integer',
        'run_id' => 'integer',
        'data_json' => 'array',
        'created_at' => 'datetime',
    ];
}

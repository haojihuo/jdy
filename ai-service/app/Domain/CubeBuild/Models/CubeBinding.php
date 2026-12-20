<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 会话和手建系统的绑定 */
class CubeBinding extends Model
{
    protected $table = 'ai_cube_bindings';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'system_app_id' => 'integer',
        'bound_by' => 'integer',
    ];
}

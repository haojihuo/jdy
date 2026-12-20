<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 代号 ↔ 真实编号 */
class CubeObject extends Model
{
    protected $table = 'ai_cube_objects';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'system_app_id' => 'integer',
        'session_id' => 'integer',
        'real_id' => 'integer',
        'generation' => 'integer',
        'fields_json' => 'array',
        'version_id' => 'integer',
        'removed' => 'boolean',
        'withdrawn' => 'boolean',
    ];
}

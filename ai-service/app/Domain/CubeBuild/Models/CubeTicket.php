<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 网关短时凭证，只存哈希 */
class CubeTicket extends Model
{
    protected $table = 'ai_cube_tickets';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'run_id' => 'integer',
        'step_id' => 'integer',
        'user_id' => 'integer',
        'epoch' => 'integer',
        'ops_json' => 'array',
        'used_json' => 'array',
        'expires_at' => 'datetime',
    ];
}

<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 一个系统一行：执行权在谁手上 */
class CubeSystem extends Model
{
    protected $table = 'ai_cube_systems';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'system_app_id' => 'integer',
        'lease_epoch' => 'integer',
        'lease_user_id' => 'integer',
        'lease_expires_at' => 'datetime',
    ];

    public function held(): bool
    {
        return $this->lease_hash !== null && $this->lease_expires_at !== null && $this->lease_expires_at->isFuture();
    }
}

<?php

namespace App\Domain\CubeBuild\Models;

use Illuminate\Database\Eloquent\Model;

/** 一次搭建 */
class CubeRun extends Model
{
    protected $table = 'ai_cube_runs';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'system_app_id' => 'integer',
        'session_id' => 'integer',
        'user_id' => 'integer',
        'plan_version' => 'integer',
        'plan_complete' => 'boolean',
        'free_replans' => 'integer',
        'checklist_json' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public const ACTIVE = ['planning', 'running', 'paused'];

    public function active(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}

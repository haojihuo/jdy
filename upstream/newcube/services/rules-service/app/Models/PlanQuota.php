<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 套餐限额项模型（行式 KV，newcube_rules）。
 *
 * 每行表示某套餐的一个数字限额，如 max_admins / max_cube_systems。
 */
class PlanQuota extends Model
{
    protected $table = 'plan_quotas';

    /** @var list<string> */
    protected $fillable = [
        'plan_id',
        'quota_key',
        'quota_value',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'plan_id' => 'integer',
        'quota_value' => 'integer',
    ];
}

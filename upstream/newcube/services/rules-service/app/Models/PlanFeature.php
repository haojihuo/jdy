<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 套餐模块开关项模型（行式 KV，newcube_rules）。
 *
 * 每行表示某套餐的一个模块开关，如 approvalFlow / apiAccess。
 */
class PlanFeature extends Model
{
    protected $table = 'plan_features';

    /** @var list<string> */
    protected $fillable = [
        'plan_id',
        'feature_key',
        'enabled',
        'config_json',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'plan_id' => 'integer',
        'enabled' => 'integer',
        'config_json' => 'array',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 套餐主表模型（rules-service 库 newcube_rules）。
 *
 * 套餐为平台级配置，不归属任何租户；走本服务默认 mysql 连接。
 */
class Plan extends Model
{
    use SoftDeletes;

    protected $table = 'plans';

    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'plan_type',
        'charge_mode',
        'price_type',
        'price',
        'discount_price',
        'default_days',
        'grace_days',
        'status',
        'confirmed',
        'default_plan',
        'sort_order',
        'description',
        'extra_json',
        'created_by',
        'updated_by',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'price' => 'decimal:2',
        'discount_price' => 'decimal:2',
        'default_days' => 'integer',
        'grace_days' => 'integer',
        'status' => 'integer',
        'confirmed' => 'integer',
        'default_plan' => 'integer',
        'sort_order' => 'integer',
        'extra_json' => 'array',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    /**
     * 套餐限额项（行式 KV）。
     *
     * @return HasMany<PlanQuota>
     */
    public function quotas(): HasMany
    {
        return $this->hasMany(PlanQuota::class, 'plan_id');
    }

    /**
     * 套餐模块开关项（行式 KV）。
     *
     * @return HasMany<PlanFeature>
     */
    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class, 'plan_id');
    }
}

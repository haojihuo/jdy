<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Company extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_CANCELLED = 'cancelled';

    /** jdy2-wxbind: hidden secrets 企业资料接口直接输出整个对象，这两项不能跟着出去；程序内部按属性读不受影响 */
    protected $hidden = ['wechat_appsecret', 'wechat_token'];

    /**
     * 允许批量写入的字段。
     * 除了公司主数据，还包含租户建库状态字段，供 provision 流程更新。
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'code',
        'contact',
        'address',
        'plan_id',
        'identity_type',
        'status',
        'creator_user_id',
        'registered_at',
        'provision_status',
        'mysql_database',
        'mongodb_database',
        'provision_error',
        'provisioned_at',
        'menu_runtime_mode',
        'menu_materialized_at',
        'wechat_appid',
        'wechat_appsecret',
        'wechat_token',
        'suspended_at',
        'suspended_reason',
        'cancelled_at',
    ];

    public const MENU_RUNTIME_SHARED_REF = 'shared_ref';

    public const MENU_RUNTIME_LOCAL_MATERIALIZED = 'local_materialized';

    public function isActive(): bool
    {
        return ($this->status ?? self::STATUS_ACTIVE) === self::STATUS_ACTIVE;
    }

    public function isSuspended(): bool
    {
        return ($this->status ?? self::STATUS_ACTIVE) === self::STATUS_SUSPENDED;
    }

    /**
     * 字段类型转换。
     *
     * @var array<string, string>
     */
    protected $casts = [
        'plan_id' => 'integer',
        'creator_user_id' => 'integer',
        'provisioned_at' => 'datetime',
        'registered_at' => 'datetime',
        'menu_materialized_at' => 'datetime',
        'suspended_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(CompanySubscription::class);
    }

    public function currentSubscription(): HasOne
    {
        return $this->hasOne(CompanySubscription::class)->where('is_current', 1);
    }

    public function subscriptionChangeLogs(): HasMany
    {
        return $this->hasMany(CompanySubscriptionChangeLog::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(CompanyContract::class);
    }

    public function weixinConfig(): HasOne
    {
        return $this->hasOne(CompanyWeixinConfig::class);
    }
}

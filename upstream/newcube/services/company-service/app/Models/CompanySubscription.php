<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Enterprise plan subscription instance (platform DB: company_subscriptions).
 *
 * Customer-manage tabs count rows with is_current=1 grouped by plan_id.
 *
 * @property Carbon $started_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $grace_ends_at
 */
class CompanySubscription extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_GRACE = 'grace';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_FROZEN = 'frozen';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_SUPERSEDED = 'superseded';

    public const SOURCE_REGISTER_DEFAULT = 'register_default';

    public const SOURCE_CERT_UPGRADE = 'cert_upgrade';

    public const SOURCE_MANUAL_ASSIGN = 'manual_assign';

    public const SOURCE_MANUAL_CHANGE = 'manual_change';

    public const SOURCE_SYSTEM_MIGRATE = 'system_migrate';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_GRACE,
        self::STATUS_EXPIRED,
        self::STATUS_FROZEN,
        self::STATUS_CANCELLED,
        self::STATUS_SUPERSEDED,
    ];

    /** @var list<string> */
    public const SOURCES = [
        self::SOURCE_REGISTER_DEFAULT,
        self::SOURCE_CERT_UPGRADE,
        self::SOURCE_MANUAL_ASSIGN,
        self::SOURCE_MANUAL_CHANGE,
        self::SOURCE_SYSTEM_MIGRATE,
    ];

    protected $table = 'company_subscriptions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'plan_id',
        'plan_code',
        'plan_name',
        'is_current',
        'status',
        'source',
        'started_at',
        'expires_at',
        'grace_ends_at',
        'default_days_snapshot',
        'grace_days_snapshot',
        'charge_mode_snapshot',
        'operator_user_id',
        'remark',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'plan_id' => 'integer',
        'is_current' => 'integer',
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'grace_ends_at' => 'datetime',
        'default_days_snapshot' => 'integer',
        'grace_days_snapshot' => 'integer',
        'operator_user_id' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(CompanySubscriptionChangeLog::class, 'subscription_id');
    }

    public function isCurrent(): bool
    {
        return (int) $this->is_current === 1;
    }

    /**
     * Derive lifecycle status from period dates (aligned with remaining_days UI).
     *
     * - frozen is preserved as an explicit admin state
     * - null expires_at → active (no fixed end)
     * - now < expires_at → active
     * - expires_at ≤ now ≤ grace_ends_at → grace
     * - now > grace_ends_at (or past expire with no grace) → expired
     */
    public static function deriveLifecycleStatus(
        ?Carbon $expiresAt,
        ?Carbon $graceEndsAt,
        ?string $currentStatus = null
    ): string {
        if ($currentStatus === self::STATUS_FROZEN) {
            return self::STATUS_FROZEN;
        }

        if ($expiresAt === null) {
            return self::STATUS_ACTIVE;
        }

        $now = Carbon::now();

        if ($now->lt($expiresAt)) {
            return self::STATUS_ACTIVE;
        }

        $graceEnd = $graceEndsAt ?? $expiresAt;
        if ($now->lte($graceEnd)) {
            return self::STATUS_GRACE;
        }

        return self::STATUS_EXPIRED;
    }
}

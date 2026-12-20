<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Audit log for enterprise subscription changes (platform DB: company_subscription_change_logs).
 *
 * @property Carbon|null $created_at
 * @property Carbon|null $from_expires_at
 * @property Carbon|null $to_expires_at
 */
class CompanySubscriptionChangeLog extends Model
{
    public const ACTION_ASSIGN = 'assign';

    public const ACTION_CHANGE = 'change';

    public const ACTION_EXTEND = 'extend';

    public const ACTION_SHORTEN = 'shorten';

    public const ACTION_FREEZE = 'freeze';

    public const ACTION_UNFREEZE = 'unfreeze';

    public const ACTION_EXPIRE = 'expire';

    public const ACTION_CANCEL = 'cancel';

    public const ACTION_MIGRATE = 'migrate';

    /** @var list<string> */
    public const ACTIONS = [
        self::ACTION_ASSIGN,
        self::ACTION_CHANGE,
        self::ACTION_EXTEND,
        self::ACTION_SHORTEN,
        self::ACTION_FREEZE,
        self::ACTION_UNFREEZE,
        self::ACTION_EXPIRE,
        self::ACTION_CANCEL,
        self::ACTION_MIGRATE,
    ];

    public $timestamps = false;

    protected $table = 'company_subscription_change_logs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'subscription_id',
        'action',
        'from_plan_id',
        'to_plan_id',
        'from_expires_at',
        'to_expires_at',
        'from_status',
        'to_status',
        'operator_user_id',
        'remark',
        'payload_json',
        'created_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'subscription_id' => 'integer',
        'from_plan_id' => 'integer',
        'to_plan_id' => 'integer',
        'from_expires_at' => 'datetime',
        'to_expires_at' => 'datetime',
        'operator_user_id' => 'integer',
        'payload_json' => 'array',
        'created_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CompanySubscription::class, 'subscription_id');
    }

    /**
     * Display label for subscription status codes (write/read snapshot & fallback).
     */
    public static function statusLabel(?string $status): ?string
    {
        if ($status === null || $status === '') {
            return null;
        }

        return match ($status) {
            'active' => "\u{6b63}\u{5e38}",
            'grace' => "\u{5bbd}\u{9650}\u{671f}",
            'expired' => "\u{5df2}\u{8fc7}\u{671f}",
            'frozen' => "\u{51bb}\u{7ed3}",
            'cancelled' => "\u{5df2}\u{53d6}\u{6d88}",
            'superseded' => "\u{5df2}\u{66ff}\u{6362}",
            default => $status,
        };
    }
}

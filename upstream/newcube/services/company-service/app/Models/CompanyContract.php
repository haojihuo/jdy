<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Enterprise contract record (platform DB: company_contracts).
 *
 * One company may have many contracts. Payment status has no "offline contract":
 * unpaid | partial | paid. Files are stored as OSS file ids.
 */
class CompanyContract extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PARTIAL = 'partial';

    public const PAYMENT_PAID = 'paid';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_PLAN_CHANGE_AUTO = 'plan_change_auto';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_EXPIRED,
    ];

    /** @var list<string> */
    public const PAYMENT_STATUSES = [
        self::PAYMENT_UNPAID,
        self::PAYMENT_PARTIAL,
        self::PAYMENT_PAID,
    ];

    /** @var list<string> */
    public const SOURCES = [
        self::SOURCE_MANUAL,
        self::SOURCE_PLAN_CHANGE_AUTO,
    ];

    protected $table = 'company_contracts';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'plan_id',
        'plan_name',
        'contract_no',
        'status',
        'payment_status',
        'contract_amount',
        'payment_amount',
        'plan_changed_at',
        'started_at',
        'expires_at',
        'signed_at',
        'planned_payment_at',
        'payment_date',
        'payment_method',
        'contract_file_id',
        'payment_voucher_file_id',
        'source',
        'operator_user_id',
        'remark',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'plan_id' => 'integer',
        'contract_amount' => 'decimal:2',
        'payment_amount' => 'decimal:2',
        'plan_changed_at' => 'date',
        'started_at' => 'date',
        'expires_at' => 'date',
        'signed_at' => 'date',
        'planned_payment_at' => 'date',
        'payment_date' => 'date',
        'contract_file_id' => 'integer',
        'payment_voucher_file_id' => 'integer',
        'operator_user_id' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

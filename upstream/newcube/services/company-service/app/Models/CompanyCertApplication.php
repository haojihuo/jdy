<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $register_date
 * @property Carbon|null $submitted_at
 * @property Carbon|null $reviewed_at
 */
class CompanyCertApplication extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CHANGE_PENDING = 'change_pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const ACTION_FIRST_CERT = 'first_cert';

    public const ACTION_UPDATE_INFO = 'update_info';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_RECOGNIZED = 'recognized';

    protected $fillable = [
        'company_id',
        'applicant_user_id',
        'action',
        'source',
        'status',
        'submitted_company_name',
        'update_content',
        'reject_reason',
        'reviewer_user_id',
        'submitted_at',
        'reviewed_at',
        'before_snapshot',
        'credit_code',
        'license_file_id',
        'enterprise_type',
        'employee_count',
        'business_scope',
        'register_date',
        'industry',
        'register_address',
        'legal_representative',
        'business_address',
        'legal_phone',
    ];

    protected $casts = [
        'applicant_user_id' => 'integer',
        'reviewer_user_id' => 'integer',
        'employee_count' => 'integer',
        'license_file_id' => 'integer',
        'register_date' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'before_snapshot' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isActiveReview(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_CHANGE_PENDING], true);
    }
}

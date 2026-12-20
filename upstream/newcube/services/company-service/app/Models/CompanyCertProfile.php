<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $register_date
 * @property Carbon|null $certified_at
 * @property Carbon|null $updated_at
 */
class CompanyCertProfile extends Model
{
    protected $fillable = [
        'company_id',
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
        'cert_source',
        'certified_at',
    ];

    protected $casts = [
        'employee_count' => 'integer',
        'license_file_id' => 'integer',
        'register_date' => 'date',
        'certified_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

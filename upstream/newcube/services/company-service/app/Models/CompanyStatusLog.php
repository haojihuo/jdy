<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyStatusLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'company_id',
        'from_status',
        'to_status',
        'reason_type',
        'reason',
        'operator_id',
        'operator_name',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'operator_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

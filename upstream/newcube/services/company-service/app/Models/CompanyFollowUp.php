<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Customer follow-up (platform DB: company_follow_ups).
 *
 * One company one row. Followers stored as JSON name snapshots:
 * [{"id":"101","name":"..."}]. Names are not refreshed when org members rename.
 */
class CompanyFollowUp extends Model
{
    protected $table = 'company_follow_ups';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'customer_portrait',
        'followers_json',
        'updated_by_user_id',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'followers_json' => 'array',
        'updated_by_user_id' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

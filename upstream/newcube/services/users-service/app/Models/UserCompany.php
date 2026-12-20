<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserCompany extends Model
{
    protected $fillable = [
        'user_id',
        'company_id',
        'member_status',
        'is_owner',
        'permission_level',
        'joined_at',
        'last_entered_at',
        'frozen_at',
        'frozen_reason',
        'frozen_by_user_id',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

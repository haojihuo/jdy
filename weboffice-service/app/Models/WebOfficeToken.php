<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $token
 * @property string $file_id
 * @property int $company_id
 * @property int $user_id
 * @property ?string $user_name
 * @property ?string $avatar_url
 * @property bool $can_edit
 * @property Carbon $expires_at
 */
class WebOfficeToken extends Model
{
    protected $table = 'weboffice_tokens';

    protected $fillable = ['token', 'file_id', 'company_id', 'user_id', 'user_name', 'avatar_url', 'can_edit', 'expires_at'];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'can_edit' => 'boolean',
        'expires_at' => 'datetime',
    ];

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}

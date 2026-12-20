<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsVerificationCode extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'mobile',
        'scene',
        'code_hash',
        'failed_attempts',
        'expires_at',
        'used_at',
        'created_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsSession extends Model
{
    protected $table = 'hs_sessions';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'system_id' => 'int',
        'company_id' => 'int',
        'user_id' => 'int',
        'primary_dept_id' => 'int',
        'dept_ids' => 'array',
        'expires_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function expired(): bool
    {
        return $this->expires_at->isPast();
    }
}

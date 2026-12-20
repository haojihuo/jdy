<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiAclGrant extends Model
{
    protected $table = 'ai_acl_grants';

    protected $fillable = [
        'company_id',
        'user_id',
        'role',
        'display_name',
        'granted_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
        'granted_by' => 'integer',
    ];
}

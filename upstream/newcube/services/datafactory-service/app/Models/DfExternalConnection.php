<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 远程数据库连接（密码仅存加密字段，勿将 password_encrypted 透出 API）。
 */
class DfExternalConnection extends Model
{
    protected $table = 'df_external_connections';

    protected $guarded = [];

    protected $hidden = [
        'password_encrypted',
    ];

    protected $casts = [
        'extra_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function datasets(): HasMany
    {
        return $this->hasMany(DfDataset::class, 'connection_id');
    }
}

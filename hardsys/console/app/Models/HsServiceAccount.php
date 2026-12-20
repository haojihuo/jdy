<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class HsServiceAccount extends Model
{
    protected $table = 'hs_service_accounts';

    protected $guarded = [];

    protected $hidden = ['token_hash', 'identity_secret'];

    protected $casts = [
        'system_id' => 'int',
        'enabled' => 'bool',
        'identity_secret' => 'encrypted',
        'last_used_at' => 'datetime',
    ];

    public function system(): BelongsTo
    {
        return $this->belongsTo(HsSystem::class, 'system_id');
    }

    /** 生成一把新 token（明文只返回这一次） @return array{token:string, prefix:string, hash:string} */
    public static function mintToken(string $account): array
    {
        $raw = $account.'.'.Str::random(48);

        return ['token' => $raw, 'prefix' => substr($raw, 0, 12), 'hash' => hash('sha256', $raw)];
    }

    public static function findByToken(string $token): ?self
    {
        if ($token === '' || strlen($token) > 200) {
            return null;
        }
        $row = self::query()->where('token_hash', hash('sha256', $token))->where('enabled', true)->first();

        return $row;
    }
}

<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class WeixinMemberBind extends Model
{
    public const SOURCE_SELF = 'self';

    public const SOURCE_ADMIN = 'admin';

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'weixin_member_bind';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'iam_user_id',
        'openid',
        'unionid',
        'nickname',
        'avatar_url',
        'member_name',
        'bind_source',
        'bound_by_user_id',
        'bound_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'iam_user_id' => 'integer',
            'bound_by_user_id' => 'integer',
            'bound_at' => 'datetime',
        ];
    }
}

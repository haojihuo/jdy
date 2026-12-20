<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class WeixinFollower extends Model
{
    public const STATUS_SUBSCRIBED = 'subscribed';

    public const STATUS_UNSUBSCRIBED = 'unsubscribed';

    public const STATUS_UNKNOWN = 'unknown';

    public const SOURCE_INBOUND = 'inbound';

    public const SOURCE_OAUTH = 'oauth';

    public const SOURCE_MANUAL = 'manual';

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'weixin_follower';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'openid',
        'unionid',
        'nickname',
        'avatar_url',
        'remark_name',
        'subscribe_status',
        'source',
        'last_interact_at',
        'profile_synced_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_interact_at' => 'datetime',
            'profile_synced_at' => 'datetime',
        ];
    }
}

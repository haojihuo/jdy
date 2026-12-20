<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class WeixinInboundMessage extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'weixin_inbound_message';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'openid',
        'nickname',
        'avatar_url',
        'msg_type',
        'content',
        'event_key',
        'wechat_msg_id',
        'raw_payload',
        'replied',
        'received_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'replied' => 'boolean',
            'received_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class WeixinAutoReply extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'weixin_auto_reply';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'keyword',
        'match_mode',
        'title',
        'description',
        'link_url',
        'image_url',
        'content',
        'enabled',
        'sort_no',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'sort_no' => 'integer',
        ];
    }
}

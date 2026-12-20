<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class WeixinArticle extends Model
{
    public const BIZ_MESSAGE = 'message';

    public const BIZ_PUBLISH = 'publish';

    public const BROADCAST_DRAFT = 'draft';

    public const BROADCAST_PROCESSING = 'processing';

    public const BROADCAST_SUCCESS = 'success';

    public const BROADCAST_FAILED = 'failed';

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'weixin_article';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'biz_type',
        'title',
        'description',
        'link_url',
        'image_url',
        'content',
        'enabled',
        'sort_no',
        'broadcast_status',
        'broadcast_msg_id',
        'broadcast_error',
        'broadcast_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'sort_no' => 'integer',
            'broadcast_at' => 'datetime',
        ];
    }
}

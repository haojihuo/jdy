<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class WeixinPush extends Model
{
    public const MODE_CUSTOMER_SERVICE = 'customer_service';

    public const MODE_TEMPLATE = 'template';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'weixin_push';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'push_mode',
        'title',
        'link_url',
        'image_url',
        'content',
        'target_openids',
        'status',
        'success_count',
        'fail_count',
        'result_detail',
        'error_message',
        'sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_openids' => 'array',
            'result_detail' => 'array',
            'success_count' => 'integer',
            'fail_count' => 'integer',
            'sent_at' => 'datetime',
        ];
    }
}

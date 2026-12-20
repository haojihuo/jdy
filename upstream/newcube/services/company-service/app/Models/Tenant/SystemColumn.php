<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 租户库系统栏目：分组与真实栏目（form/dashboard/aggregate）共表。
 */
class SystemColumn extends Model
{
    use SoftDeletes;

    public const TYPE_GROUP = 'group';

    public const TYPE_FORM = 'form';

    public const TYPE_DASHBOARD = 'dashboard';

    public const TYPE_AGGREGATE = 'aggregate';

    public const TYPE_FLOW_FORM = 'flow_form';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_GROUP,
        self::TYPE_FORM,
        self::TYPE_DASHBOARD,
        self::TYPE_AGGREGATE,
        self::TYPE_FLOW_FORM,
        'custom_page', // jdy2-overlay: custom page column（自定义页面，内容在 page-service）
    ];

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'system_columns';

    /** @var list<string> */
    protected $fillable = [
        'system_app_id',
        'parent_id',
        'node_type',
        'name',
        'sort_no',
        'code',
        'status',
        'client_node_id',
        'created_by_user_id',
        'updated_by_user_id',
        'version',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'system_app_id' => 'integer',
        'parent_id' => 'integer',
        'sort_no' => 'float',
        'version' => 'integer',
        'created_by_user_id' => 'integer',
        'updated_by_user_id' => 'integer',
    ];

    public static function isRealColumn(string $type): bool
    {
        return $type !== self::TYPE_GROUP;
    }
}

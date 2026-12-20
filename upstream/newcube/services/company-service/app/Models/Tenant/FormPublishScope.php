<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 表单发布数据权限块。
 */
class FormPublishScope extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'form_publish_scope';

    /** 仅添加数据 */
    public const DATA_SCOPE_ADD_ONLY = 'add_only';

    /** 添加并管理本人数据 */
    public const DATA_SCOPE_MANAGE_OWN = 'manage_own';

    /** 添加并管理本部门数据 */
    public const DATA_SCOPE_MANAGE_DEPT = 'manage_dept';

    /** 添加并管理全部数据 */
    public const DATA_SCOPE_MANAGE_ALL = 'manage_all';

    /** 图一该系统配置的全部成员 */
    public const MEMBER_SCOPE_ALL = 'all';

    /** 自定义指定成员 */
    public const MEMBER_SCOPE_CUSTOM = 'custom';

    /**
     * @var list<string>
     */
    public const DATA_SCOPES = [
        self::DATA_SCOPE_ADD_ONLY,
        self::DATA_SCOPE_MANAGE_OWN,
        self::DATA_SCOPE_MANAGE_DEPT,
        self::DATA_SCOPE_MANAGE_ALL,
    ];

    /**
     * @var list<string>
     */
    public const MEMBER_SCOPES = [
        self::MEMBER_SCOPE_ALL,
        self::MEMBER_SCOPE_CUSTOM,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'publish_id',
        'system_app_id',
        'column_id',
        'name',
        'data_scope',
        'member_scope',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'publish_id' => 'integer',
            'system_app_id' => 'integer',
            'column_id' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<FormPublish, $this>
     */
    public function publish(): BelongsTo
    {
        return $this->belongsTo(FormPublish::class, 'publish_id');
    }

    /**
     * @return HasMany<FormPublishScopeMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(FormPublishScopeMember::class, 'scope_id');
    }
}

<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 表单发布自定义权限成员（仅 member_scope=custom）。
 */
class FormPublishScopeMember extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'form_publish_scope_member';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'scope_id',
        'publish_id',
        'system_app_id',
        'iam_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'scope_id' => 'integer',
            'publish_id' => 'integer',
            'system_app_id' => 'integer',
            'iam_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<FormPublishScope, $this>
     */
    public function scope(): BelongsTo
    {
        return $this->belongsTo(FormPublishScope::class, 'scope_id');
    }

    /**
     * @return BelongsTo<FormPublish, $this>
     */
    public function publish(): BelongsTo
    {
        return $this->belongsTo(FormPublish::class, 'publish_id');
    }

    /**
     * @return BelongsTo<IamUser, $this>
     */
    public function iamUser(): BelongsTo
    {
        return $this->belongsTo(IamUser::class, 'iam_user_id');
    }
}

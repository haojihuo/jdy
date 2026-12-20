<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 栏目表单发布主记录。
 */
class FormPublish extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'form_publish';

    public const STATUS_PUBLISHED = 1;

    public const STATUS_OFFLINE = 0;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'system_app_id',
        'column_id',
        'definition_id',
        'form_key',
        'status',
        'version',
        'published_by',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'system_app_id' => 'integer',
            'column_id' => 'integer',
            'definition_id' => 'integer',
            'status' => 'integer',
            'version' => 'integer',
            'published_by' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<FormPublishScope, $this>
     */
    public function scopes(): HasMany
    {
        return $this->hasMany(FormPublishScope::class, 'publish_id');
    }

    /**
     * @return HasMany<FormPublishScopeMember, $this>
     */
    public function scopeMembers(): HasMany
    {
        return $this->hasMany(FormPublishScopeMember::class, 'publish_id');
    }
}

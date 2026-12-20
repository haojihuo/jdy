<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdminPermGroup extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'admin_perm_group';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'domain',
        'name',
        'sort_order',
        'status',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'sort_order' => 'integer',
            'status' => 'integer',
            'created_by' => 'integer',
        ];
    }

    /**
     * @return HasMany<AdminPermGroupMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(AdminPermGroupMember::class, 'group_id');
    }

    /**
     * @return HasMany<AdminPermGroupItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(AdminPermGroupItem::class, 'group_id');
    }

    /**
     * @return HasMany<AdminPermBuildScope, $this>
     */
    public function buildScopes(): HasMany
    {
        return $this->hasMany(AdminPermBuildScope::class, 'group_id');
    }
}

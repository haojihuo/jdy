<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminPermBuildScope extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'admin_perm_build_scope';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'group_id',
        'scope_mode',
        'system_app_id',
        'column_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'group_id' => 'integer',
            'system_app_id' => 'integer',
            'column_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<AdminPermGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AdminPermGroup::class, 'group_id');
    }
}

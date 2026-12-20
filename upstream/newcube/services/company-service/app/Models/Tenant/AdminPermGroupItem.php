<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminPermGroupItem extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'admin_perm_group_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'group_id',
        'perm_key',
        'access_level',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'group_id' => 'integer',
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

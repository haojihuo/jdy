<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrgMemberTransferLog extends Model
{
    public const TYPE_ADD_DEPT = 'add_dept';

    public const TYPE_REMOVE_DEPT = 'remove_dept';

    public const TYPE_CHANGE_PRIMARY = 'change_primary';

    public const TYPE_SET_HEAD = 'set_head';

    public const TYPE_BATCH_ADJUST = 'batch_adjust';

    public const UPDATED_AT = null;

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'org_member_transfer_log';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'iam_user_id',
        'user_id',
        'transfer_type',
        'reason',
        'remark',
        'operated_by_user_id',
        'effective_at',
        'snapshot_before',
        'snapshot_after',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_at' => 'datetime',
            'snapshot_before' => 'array',
            'snapshot_after' => 'array',
        ];
    }

    /**
     * @return HasMany<OrgMemberTransferLogItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrgMemberTransferLogItem::class, 'transfer_log_id');
    }
}

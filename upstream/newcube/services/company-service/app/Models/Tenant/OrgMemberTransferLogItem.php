<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrgMemberTransferLogItem extends Model
{
    public const ACTION_ADD = 'add';

    public const ACTION_REMOVE = 'remove';

    public const ACTION_SET_PRIMARY = 'set_primary';

    public const ACTION_UNSET_PRIMARY = 'unset_primary';

    public const ACTION_SET_HEAD = 'set_head';

    public const ACTION_UNSET_HEAD = 'unset_head';

    public const UPDATED_AT = null;

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'org_member_transfer_log_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'transfer_log_id',
        'action',
        'dept_id',
        'dept_name',
        'is_dept_head',
        'is_primary',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_dept_head' => 'boolean',
            'is_primary' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<OrgMemberTransferLog, $this>
     */
    public function transferLog(): BelongsTo
    {
        return $this->belongsTo(OrgMemberTransferLog::class, 'transfer_log_id');
    }
}

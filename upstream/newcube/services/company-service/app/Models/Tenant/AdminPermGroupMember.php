<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminPermGroupMember extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'admin_perm_group_member';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'group_id',
        'iam_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'group_id' => 'integer',
            'iam_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<AdminPermGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AdminPermGroup::class, 'group_id');
    }

    /**
     * @return BelongsTo<IamUser, $this>
     */
    public function iamUser(): BelongsTo
    {
        return $this->belongsTo(IamUser::class, 'iam_user_id');
    }
}

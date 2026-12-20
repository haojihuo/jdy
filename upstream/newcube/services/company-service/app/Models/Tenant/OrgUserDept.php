<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrgUserDept extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'org_user_dept';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'iam_user_id',
        'dept_id',
        'is_primary',
        'is_dept_head',
        'joined_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'is_dept_head' => 'boolean',
            'joined_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IamUser, $this>
     */
    public function iamUser(): BelongsTo
    {
        return $this->belongsTo(IamUser::class, 'iam_user_id');
    }

    /**
     * @return BelongsTo<OrgDept, $this>
     */
    public function dept(): BelongsTo
    {
        return $this->belongsTo(OrgDept::class, 'dept_id');
    }
}

<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SysAppAccessMember extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'sys_app_access_member';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'system_app_id',
        'iam_user_id',
        'status',
        'granted_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'system_app_id' => 'integer',
            'iam_user_id' => 'integer',
            'status' => 'integer',
            'granted_by' => 'integer',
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
     * @return BelongsTo<SystemApp, $this>
     */
    public function systemApp(): BelongsTo
    {
        return $this->belongsTo(SystemApp::class, 'system_app_id');
    }
}

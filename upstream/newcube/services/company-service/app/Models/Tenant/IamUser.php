<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class IamUser extends Model
{
    use SoftDeletes;

    public const PERMISSION_SUPER_ADMIN = 'super_admin';

    public const PERMISSION_ADMIN = 'admin';

    public const PERMISSION_EMPLOYEE = 'employee';

    public const EMPLOYMENT_ACTIVE = 1;

    public const EMPLOYMENT_LEFT = 2;

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'iam_user';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'user_id',
        'employee_no',
        'display_name',
        'avatar_file_id',
        'email',
        'permission_level',
        'primary_dept_id',
        'employment_status',
        'remark',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'avatar_file_id' => 'integer',
            'primary_dept_id' => 'integer',
            'employment_status' => 'integer',
        ];
    }

    /**
     * @return HasMany<OrgUserDept, $this>
     */
    public function userDepartments(): HasMany
    {
        return $this->hasMany(OrgUserDept::class, 'iam_user_id');
    }
}

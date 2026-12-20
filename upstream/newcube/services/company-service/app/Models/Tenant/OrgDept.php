<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrgDept extends Model
{
    use SoftDeletes;

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'org_dept';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'parent_id',
        'name',
        'sort_order',
        'status',
        'path',
        'depth',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'sort_order' => 'integer',
            'status' => 'integer',
            'depth' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OrgDept, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<OrgUserDept, $this>
     */
    public function userDepartments(): HasMany
    {
        return $this->hasMany(OrgUserDept::class, 'dept_id');
    }
}

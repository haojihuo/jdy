<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HsSystem extends Model
{
    protected $table = 'hs_systems';

    protected $guarded = [];

    protected $casts = [
        'settings' => 'array',
        'visibility' => 'array',
        'manifest' => 'array',
        'company_id' => 'int',
        'created_by' => 'int',
        'current_version_id' => 'int',
        'current_deployment_id' => 'int',
    ];

    public const LEVELS = ['super_admin', 'admin', 'employee'];

    public function serviceAccount(): HasOne
    {
        return $this->hasOne(HsServiceAccount::class, 'system_id');
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(HsScope::class, 'system_id');
    }

    public function roleMappings(): HasMany
    {
        return $this->hasMany(HsRoleMapping::class, 'system_id');
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(HsDeployment::class, 'system_id');
    }

    public function currentDeployment(): BelongsTo
    {
        return $this->belongsTo(HsDeployment::class, 'current_deployment_id');
    }

    public function isDeployed(): bool
    {
        return $this->status === 'deployed' && $this->current_deployment_id !== null;
    }

    /** @return array{all:bool, levels:list<string>, dept_ids:list<int>, user_ids:list<int>} */
    public function visibilityRule(): array
    {
        $v = (array) ($this->visibility ?? []);

        return [
            'all' => (bool) ($v['all'] ?? false),
            'levels' => array_values(array_intersect(array_map('strval', (array) ($v['levels'] ?? [])), self::LEVELS)),
            'dept_ids' => array_values(array_map('intval', (array) ($v['dept_ids'] ?? []))),
            'user_ids' => array_values(array_map('intval', (array) ($v['user_ids'] ?? []))),
        ];
    }

    /**
     * 某成员能不能在左侧栏看到这个系统。企业超管永远可见（它要能进去管）。
     *
     * @param  list<int>  $deptIds
     */
    public function visibleTo(int $userId, string $level, array $deptIds): bool
    {
        if ($level === 'super_admin') {
            return true;
        }
        $r = $this->visibilityRule();
        if ($r['all']) {
            return true;
        }
        if (in_array($level, $r['levels'], true) || in_array($userId, $r['user_ids'], true)) {
            return true;
        }

        return array_intersect($deptIds, $r['dept_ids']) !== [];
    }
}

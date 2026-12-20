<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台权限域（管理员权限配置页签）。
 *
 * 存放于平台主库 newcube（backend）。
 */
class PlatformPermDomain extends Model
{
    protected $table = 'platform_perm_domain';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'domain_key',
        'name',
        'icon',
        'sort_order',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'status' => 'integer',
        ];
    }
}

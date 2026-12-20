<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

/**
 * 仪表盘定义版本：每次保存 insert 一行，不覆盖旧稿。
 */
class DashboardDefinition extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'dashboard_definitions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'system_app_id',
        'column_id',
        'version',
        'schema_json',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'system_app_id' => 'integer',
            'column_id' => 'integer',
            'version' => 'integer',
            'schema_json' => 'array',
            'created_by' => 'integer',
        ];
    }
}

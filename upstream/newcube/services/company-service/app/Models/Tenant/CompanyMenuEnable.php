<?php

namespace App\Models\Tenant;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Model;

class CompanyMenuEnable extends Model
{
    public $timestamps = false;

    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'company_menu_enable';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'route_key',
        'is_enabled',
        'updated_by',
        'updated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'is_enabled' => 'integer',
            'updated_by' => 'integer',
            'updated_at' => 'datetime',
        ];
    }
}

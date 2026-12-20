<?php

namespace App\Models\Tenant;

use App\Support\SystemAppIconUrl;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class SystemApp extends Model
{
    protected $connection = TenantConnectionManager::MYSQL_CONNECTION;

    protected $table = 'system_apps';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'icon',
        'code',
        'created_by_user_id',
    ];

    protected function icon(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => SystemAppIconUrl::expandForResponse($value),
            set: fn (?string $value) => SystemAppIconUrl::normalizeForStorage($value),
        );
    }
}

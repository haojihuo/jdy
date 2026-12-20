<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 平台菜单模板（与 GET /api/v1/users/menu 全量对应）。
 *
 * 存放于平台主库 newcube（backend）。
 */
class PlatformMenuTemplate extends Model
{
    protected $table = 'platform_menu_template';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'route_key',
        'title',
        'i18n_key',
        'icon',
        'sort_order',
        'menu_type',
        'perm_key',
        'domain',
        'visibility_rule',
        'ui_placement',
        'assignable_to_employee',
        'audience',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'sort_order' => 'integer',
            'assignable_to_employee' => 'integer',
            'status' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<PlatformMenuTemplate, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<PlatformMenuTemplate, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order');
    }
}

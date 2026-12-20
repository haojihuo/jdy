<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 一个「自定义页面」栏目对应的页面。
 *
 * @property int $id
 * @property int $company_id
 * @property int $system_id
 * @property int $column_id
 * @property string $name
 * @property string $status
 * @property int|null $current_version_id
 * @property int|null $published_version_id
 */
class Page extends Model
{
    use BelongsToCompany;

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    protected $table = 'pg_pages';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'system_id' => 'integer',
        'column_id' => 'integer',
        'current_version_id' => 'integer',
        'published_version_id' => 'integer',
        'published_at' => 'datetime',
        'published_by' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function versions(): HasMany
    {
        return $this->hasMany(PageVersion::class, 'page_id');
    }
}

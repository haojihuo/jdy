<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 平台示例页模板（平台后台 X5，表 pg_templates）。平台级，不分企业（没有 BelongsToCompany）：
 * 只有 /pages/admin/*（平台企业超管 / 管理员）能写；企业只能读 status=published 的、复制到自己的页面。
 *
 * @property int $id
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property array $manifest
 * @property string $source
 * @property string $status
 * @property int $sort
 * @property int $use_count
 */
class PageTemplate extends Model
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const OFFLINE = 'offline';

    protected $table = 'pg_templates';

    protected $guarded = ['id'];

    protected $casts = [
        'manifest' => 'array',
        'sort' => 'integer',
        'use_count' => 'integer',
        'source_company_id' => 'integer',
        'source_page_id' => 'integer',
        'source_version_id' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
        'published_by' => 'integer',
        'published_at' => 'datetime',
    ];
}

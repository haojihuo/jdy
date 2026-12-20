<?php

namespace App\Site\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 一家企业一个站点（sites.company_id 唯一，H4）。settings = 配置里除 pages 以外的全部段（S1-接口 §2）。
 *
 * @property int $id
 * @property int $company_id
 * @property string $slug
 * @property string $public_key
 * @property string $theme
 * @property array $settings
 * @property int $revision
 * @property string $status
 * @property bool $offline
 * @property bool $maintenance
 * @property string $review_status
 * @property ?int $published_version_id
 * @property int $owner_user_id
 */
class Site extends Model
{
    protected $table = 'sites';

    protected $guarded = ['id'];

    protected $casts = [
        'settings' => 'array',
        'offline' => 'boolean',
        'maintenance' => 'boolean',
        'revision' => 'integer',
        'company_id' => 'integer',
        'owner_user_id' => 'integer',
        'published_version_id' => 'integer',
        'published_at' => 'datetime',
        'offline_at' => 'datetime',
        'maintenance_at' => 'datetime',
    ];

    public function pages(): HasMany
    {
        return $this->hasMany(SitePage::class)->orderBy('sort')->orderBy('id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(SiteVersion::class);
    }

    /** 公开访问现在应该能看到页面吗（发布过、没撤回、没下线、没维护） */
    public function isLive(): bool
    {
        return $this->status === 'published' && ! $this->offline && ! $this->maintenance && $this->published_version_id !== null;
    }
}

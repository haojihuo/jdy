<?php

namespace App\Site\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 发布快照。status：building → live | pending_review | failed；被换下来的 live → superseded；审核驳回 → rejected。
 *
 * @property int $id
 * @property int $site_id
 * @property int $version
 * @property string $status
 * @property array $config
 */
class SiteVersion extends Model
{
    protected $table = 'site_versions';

    protected $guarded = ['id'];

    protected $casts = [
        'config' => 'array',
        'version' => 'integer',
        'site_id' => 'integer',
        'file_count' => 'integer',
        'bytes' => 'integer',
        'published_at' => 'datetime',
    ];

    /** 发布时记在快照里：这一版只公开已提交的记录（XK）。改造前发布的版本没有，线上继续连草稿一起显示，下次发布才变 */
    public const SUBMITTED_ONLY = 'submitted_only';

    /** 线上读内容用的配置 */
    public function liveConfig(): array
    {
        $config = (array) $this->config;
        if (! empty($config[self::SUBMITTED_ONLY])) {
            return $this->siteConfig();
        }
        foreach ((array) ($config['pages'] ?? []) as $i => $p) {
            foreach ((array) ($p['sections'] ?? []) as $j => $s) {
                if (is_array($s['source'] ?? null)) {
                    $config['pages'][$i]['sections'][$j]['source']['drafts'] = true;
                }
            }
        }

        return $config;
    }

    /** 站点配置本身（给人看、拿去还原用） */
    public function siteConfig(): array
    {
        return array_diff_key((array) $this->config, [self::SUBMITTED_ONLY => true]);
    }

    /** 列表里不带整份配置 */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'status' => $this->status,
            'note' => $this->note,
            'actor_type' => $this->actor_type,
            'created_by' => $this->created_by,
            'published_at' => $this->published_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'file_count' => $this->file_count,
            'bytes' => $this->bytes,
            'error' => $this->error,
        ];
    }
}

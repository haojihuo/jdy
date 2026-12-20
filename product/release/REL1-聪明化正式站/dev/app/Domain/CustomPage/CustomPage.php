<?php

namespace App\Domain\CustomPage;

use Illuminate\Database\Eloquent\Model;

/**
 * 一个「标准能力满足不了」的需求点 → 一个自定义页面（ai_custom_pages）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $session_id
 * @property string $point_key
 * @property string $name
 * @property string|null $parent_key
 * @property array|null $spec
 * @property string|null $spec_text
 * @property string $status
 * @property int|null $system_app_id
 * @property int|null $column_id
 * @property int|null $page_id
 * @property int|null $run_id
 * @property int $attempts
 * @property string|null $error
 */
class CustomPage extends Model
{
    /** 需求书还没写 */
    public const SPEC_PENDING = 'spec_pending';

    /** 需求书写好了，等发布 */
    public const SPEC_READY = 'spec_ready';

    /** 已交给页面 AI，在做 */
    public const GENERATING = 'generating';

    /** 页面已生成（并已发布到栏目） */
    public const READY = 'ready';

    /** 生成失败 = 「待生成」，可重试 */
    public const FAILED = 'failed';

    /** 企业没开通页面 AI：只出需求书，不生成 */
    public const NOT_ENABLED = 'not_enabled';

    /** 一个会话最多几个自定义页面（再多说明匹配判得太松） */
    public const MAX_PER_SESSION = 8;

    protected $table = 'ai_custom_pages';

    protected $fillable = [
        'company_id', 'session_id', 'point_key', 'name', 'parent_key', 'spec', 'spec_text', 'status',
        'system_app_id', 'column_id', 'page_id', 'run_id', 'attempts', 'error',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'spec' => 'array',
        'system_app_id' => 'integer',
        'column_id' => 'integer',
        'page_id' => 'integer',
        'run_id' => 'integer',
        'attempts' => 'integer',
    ];

    /** 平台上已经有东西了（建了栏目 / 交给了页面 AI）：改判、删除都要小心 */
    public function materialized(): bool
    {
        return (int) $this->column_id > 0 || (int) $this->page_id > 0;
    }

    /** 栏目的幂等键（company-service 的 client_node_id） */
    public function columnKey(): string
    {
        return 'cpg_'.$this->session_id.'_'.$this->point_key;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => (int) $this->id,
            'point_key' => $this->point_key,
            'name' => $this->name,
            'parent_key' => $this->parent_key,
            'status' => $this->status,
            'spec' => $this->spec,
            'spec_text' => $this->spec_text,
            'system_app_id' => $this->system_app_id,
            'column_id' => $this->column_id,
            'page_id' => $this->page_id,
            'run_id' => $this->run_id,
            'attempts' => (int) $this->attempts,
            'error' => $this->error,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

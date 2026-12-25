<?php

namespace App\Models;

use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Model;

class AiPromptTemplate extends Model
{
    protected $table = 'ai_prompt_templates';

    protected $fillable = [
        'code',
        'stage',
        'variant',
        'version',
        'name',
        'system_prompt',
        'user_prompt_tpl',
        'json_schema',
        'model',
        'use_reasoner',
        'is_active',
        'company_ids',
        'note',
        'created_by',
        'updated_by',
        'activated_at',
        'activated_by',
    ];

    protected $casts = [
        'stage' => Stage::class,
        'version' => 'integer',
        'json_schema' => 'array',
        'company_ids' => 'array',
        'use_reasoner' => 'boolean',
        'is_active' => 'boolean',
        'activated_at' => 'datetime',
    ];

    /** 取某阶段当前生效的最高版本提示词；找不到则由调用方回退到代码内置默认值 */
    public static function activeFor(Stage $stage): ?self
    {
        return static::query()
            ->where('stage', $stage->value)
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * 平台后台 X4：某阶段（及变体）对某企业实际生效的库版本。
     *   1. 生效中、且灰度名单（company_ids）含这家企业的，取版本最高的；
     *   2. 否则取生效中、全量（company_ids 为 NULL）的版本最高的；
     *   3. 都没有 → null，调用方回退到代码内置版。
     * 空数组名单 = 谁也不命中（不会被当成全量）。
     */
    public static function effectiveFor(Stage $stage, string $variant = '', ?int $companyId = null): ?self
    {
        $rows = static::query()
            ->where('stage', $stage->value)
            ->where('variant', $variant)
            ->where('is_active', true)
            ->orderByDesc('version')
            ->get();

        if ($companyId !== null && $companyId > 0) {
            foreach ($rows as $row) {
                if ($row->isGray() && in_array($companyId, $row->grayCompanyIds(), true)) {
                    return $row;
                }
            }
        }

        foreach ($rows as $row) {
            if (! $row->isGray()) {
                return $row;
            }
        }

        return null;
    }

    public function isGray(): bool
    {
        return $this->getAttribute('company_ids') !== null;
    }

    /** @return list<int> */
    public function grayCompanyIds(): array
    {
        $ids = $this->getAttribute('company_ids');

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }
}

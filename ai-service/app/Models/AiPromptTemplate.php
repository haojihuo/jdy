<?php

namespace App\Models;

use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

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
        'version' => 'integer',
        'json_schema' => 'array',
        'company_ids' => 'array',
        'use_reasoner' => 'boolean',
        'is_active' => 'boolean',
        'activated_at' => 'datetime',
    ];

    /**
     * 库里的阶段值不在 Stage 里（手工改库、旧版本留下的）时读成 null，由调用方跳过，不让一行坏数据拖垮整个列表；写入时不认识的值直接拒绝。
     *
     * @return Attribute<?Stage, Stage|string>
     */
    protected function stage(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $v): ?Stage => is_string($v) ? Stage::tryFrom($v) : null,
            set: static function (mixed $v): string {
                $stage = $v instanceof Stage ? $v : Stage::tryFrom(is_string($v) ? $v : '');

                return $stage?->value ?? throw new InvalidArgumentException('提示词的阶段不对：'.(is_scalar($v) ? mb_substr((string) $v, 0, 32) : gettype($v)));
            },
        );
    }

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

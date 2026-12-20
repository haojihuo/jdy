<?php

namespace App\Domain\Generation\Contract;

/**
 * 字段 code 生成器。
 *
 * code 是表单数据在 Mongo root_values / subform 行里的存储键，也是打印模板
 * binding.fieldCode 的挂钩点，forms-service 的 FieldCodeGuard 要求：非空、
 * 同表单内唯一、不以下划线开头。
 *
 * 刻意不让模型生成 code —— 那是最高频的校验失败来源（重复、中文、空、以 _ 开头）。
 * 模型只负责给一个语义化的英文 key（提示词里要求），这里负责清洗、兜底和去重。
 */
class FieldCodeGenerator
{
    private const MAX_LENGTH = 48;

    /** MySQL/Mongo 里不适合当键名，或与系统字段冲突的保留词 */
    private const RESERVED = [
        'id', '_id', 'code', 'type', 'status', 'created_at', 'updated_at', 'deleted_at',
        'created_by', 'updated_by', 'company_id', 'system_id', 'column_id',
        'definition_id', 'form_key', 'root_values', 'subform_values', 'parent_id',
    ];

    /** @var array<string, true> 已占用的 code，保证同表单唯一 */
    private array $used = [];

    /**
     * @param  array<int, string>  $existing  已存在的 code（人工编辑过的表单再生成时传入）
     */
    public function __construct(array $existing = [])
    {
        foreach ($existing as $code) {
            if (is_string($code) && $code !== '') {
                $this->used[$code] = true;
            }
        }
    }

    /**
     * 由模型给的语义 key（和中文 label 兜底）生成唯一合法 code。
     *
     * @param  string|null  $key  模型给的英文语义键，如 customer_name
     * @param  string|null  $label  中文名，仅在 key 不可用时参与兜底
     * @param  string  $fallbackPrefix  两者都不可用时的前缀
     */
    public function generate(?string $key, ?string $label = null, string $fallbackPrefix = 'field'): string
    {
        $base = $this->sanitize($key);

        if ($base === '') {
            // label 通常是中文，sanitize 后往往为空，这里只是兜个底：
            // 万一模型给的是英文 label 就能用上
            $base = $this->sanitize($label);
        }

        if ($base === '') {
            $base = $fallbackPrefix;
        }

        return $this->claimUnique($base);
    }

    /** 已有 code 想直接沿用时，仍要过一遍合法性与唯一性 */
    public function adopt(?string $code, ?string $label = null): string
    {
        return $this->generate($code, $label);
    }

    public function isUsed(string $code): bool
    {
        return isset($this->used[$code]);
    }

    /** @return array<int, string> */
    public function usedCodes(): array
    {
        return array_keys($this->used);
    }

    /**
     * 清洗成 snake_case 的 [a-z0-9_]，并消除所有会被 FieldCodeGuard 拒绝的形态。
     */
    private function sanitize(?string $value): string
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return '';
        }

        // camelCase → snake_case，再把非法字符全部换成下划线
        $snake = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $raw);
        $snake = strtolower($snake);
        $snake = (string) preg_replace('/[^a-z0-9_]+/', '_', $snake);
        $snake = (string) preg_replace('/_+/', '_', $snake);
        $snake = trim($snake, '_');

        if ($snake === '') {
            return '';
        }

        // 不能以数字开头（当键名不友好），也不能命中保留词
        if (preg_match('/^\d/', $snake) === 1) {
            $snake = 'f_'.$snake;
        }

        if (in_array($snake, self::RESERVED, true)) {
            $snake .= '_field';
        }

        return mb_substr($snake, 0, self::MAX_LENGTH);
    }

    /** 冲突时追加 _2、_3…… 并保证追加后仍不超长 */
    private function claimUnique(string $base): string
    {
        if (! isset($this->used[$base])) {
            $this->used[$base] = true;

            return $base;
        }

        for ($i = 2; $i < 10000; $i++) {
            $suffix = '_'.$i;
            $candidate = mb_substr($base, 0, self::MAX_LENGTH - mb_strlen($suffix)).$suffix;

            if (! isset($this->used[$candidate])) {
                $this->used[$candidate] = true;

                return $candidate;
            }
        }

        // 理论上到不了这里；真到了就用随机后缀保证不阻塞生成
        $candidate = mb_substr($base, 0, self::MAX_LENGTH - 7).'_'.substr(bin2hex(random_bytes(3)), 0, 6);
        $this->used[$candidate] = true;

        return $candidate;
    }
}

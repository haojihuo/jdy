<?php

namespace App\Domain\Generation\Contract;

/**
 * 蓝图内部业务 key 的生成器（模块 key、栏目 key）。
 *
 * 和 FieldCodeGenerator 的区别：这些 key 不落库、不参与 FieldCodeGuard，
 * 只在蓝图内部互相引用，所以没有保留词限制，但必须全局唯一且稳定 ——
 * 一旦被下游阶段引用（parent_key / targetFormKey），改名就等于断链。
 */
class BlueprintKeyGenerator
{
    private const MAX_LENGTH = 40;

    /** @var array<string, true> */
    private array $used = [];

    /** @param array<int, string> $existing */
    public function __construct(array $existing = [])
    {
        foreach ($existing as $key) {
            if (is_string($key) && $key !== '') {
                $this->used[$key] = true;
            }
        }
    }

    /**
     * @param  string|null  $raw  模型给的 key
     * @param  string  $prefix  强制前缀，如 grp_ / frm_；已带该前缀则不重复添加
     * @param  string  $fallback  清洗后为空时的兜底词根
     */
    public function generate(?string $raw, string $prefix = '', string $fallback = 'item'): string
    {
        $base = $this->sanitize($raw);

        if ($base === '') {
            $base = $fallback;
        }

        if ($prefix !== '' && ! str_starts_with($base, $prefix)) {
            $base = $prefix.$base;
        }

        $base = mb_substr($base, 0, self::MAX_LENGTH);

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

        $candidate = mb_substr($base, 0, self::MAX_LENGTH - 7).'_'.substr(bin2hex(random_bytes(3)), 0, 6);
        $this->used[$candidate] = true;

        return $candidate;
    }

    public function isUsed(string $key): bool
    {
        return isset($this->used[$key]);
    }

    private function sanitize(?string $value): string
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return '';
        }

        $snake = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $raw);
        $snake = strtolower($snake);
        $snake = (string) preg_replace('/[^a-z0-9_]+/', '_', $snake);
        $snake = (string) preg_replace('/_+/', '_', $snake);

        return trim($snake, '_');
    }
}

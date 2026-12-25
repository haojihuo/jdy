<?php

namespace App\Tools\Runtime;

use App\Tools\Definition\ToolDefinition;

/**
 * 每一项识别结果可不可靠（契约 product/76 第 5 节）：ok 校验通过 / unknown 请核对 / review 有疑点 / missing 没认出来。
 * 服务没给把握度就说「请核对」，不编数字。总开关关着时不出这一段。
 */
final class ResultChecks
{
    public const UNKNOWN = ['level' => 'unknown', 'text' => '请核对'];

    public const MISSING = ['level' => 'missing', 'text' => '没认出，请手填'];

    public static function on(): bool
    {
        return (bool) config('extensions.enabled', false);
    }

    /** 证照上的一项 @return array{level: string, text: string} */
    public static function ocr(string $template, string $key, mixed $value): array
    {
        return match (true) {
            self::empty($value) => self::MISSING,
            $template === 'biz_license' && $key === 'credit_code' && is_string($value) => CreditCode::check($value),
            default => self::UNKNOWN,
        };
    }

    /**
     * 收口后的结果逐项定级。只有拿不出把握度的项才有；给了把握度的照原来的显示。
     *
     * @param  array<string, mixed>  $outcome  各处理方式返回的结果（已按市场规则裁剪）
     * @param  array<string, mixed>  $outputs  收口后的值
     * @param  array<string, float|null>  $confidence
     * @return array<string, array{level: string, text: string}>
     */
    public static function build(ToolDefinition $def, array $outcome, array $outputs, array $confidence): array
    {
        $ocr = $def->logic->mode === 'ocr';
        $given = is_array($outcome['checks'] ?? null) ? $outcome['checks'] : [];
        $out = [];
        foreach ($def->outputs as $p) {
            $v = $outputs[$p->key] ?? null;
            if ($ocr && array_key_exists($p->key, (array) $outcome['outputs'])) {
                $out[$p->key] = self::ocr((string) $def->logic->ocrTemplate, $p->key, $v);
            } elseif (self::empty($v)) {
                if (isset($given[$p->key])) {
                    $out[$p->key] = self::MISSING;
                }
            } elseif (isset($given[$p->key])) {
                $out[$p->key] = $given[$p->key];
            } elseif (($confidence[$p->key] ?? null) === null) {
                $out[$p->key] = self::UNKNOWN;
            }
        }

        return $out;
    }

    public static function empty(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }

    /**
     * 一项内容都没有 = 没做成。证照上空表格也算没有；大模型回答「一条都没有」（空表格、空多选）是正常答案。
     *
     * @param  array<string, mixed>  $outputs
     */
    public static function nothing(string $mode, array $outputs): bool
    {
        if ($mode === 'hazard') {
            return false;
        }
        foreach ($outputs as $v) {
            if (! self::empty($v) || ($v === [] && $mode !== 'ocr')) {
                return false;
            }
        }

        return true;
    }
}

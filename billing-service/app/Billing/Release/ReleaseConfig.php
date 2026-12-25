<?php

namespace App\Billing\Release;

use App\Billing\Support\BillingException;

/** 规则的键、默认值、范围（契约 67 §4）。范围只认这里，页面上的提示只是提示。 */
final class ReleaseConfig
{
    public const DEFAULTS = [
        'plan.buffer_days' => 60,
        'plan.keep_days' => 180,
        'plan.remind_before' => [30, 15, 7, 3, 1],
        'plan.allow_stay_free' => true,
        'market.retention_days' => 180,
        'market.trash_days' => 30,
        'notice.buffer_every_days' => 7,
        'notice.buffer_daily_last' => 7,
        'notice.purge_before' => [60, 30, 14, 7, 3, 1],
        'batch.freeze_max' => 20,
        'batch.purge_max' => 5,
        'batch.approval' => 'manual',
        'hold.max_days' => 30,
    ];

    public const LIMITS = [
        'plan.buffer_days' => [30, 365],
        'plan.keep_days' => [90, 730],
        'market.retention_days' => [90, 730],
        'market.trash_days' => [30, 365],
        'notice.buffer_every_days' => [1, 14],
        'notice.buffer_daily_last' => [3, 14],
        'batch.freeze_max' => [1, 50],
        'batch.purge_max' => [1, 20],
        'hold.max_days' => [7, 90],
    ];

    public const LABELS = [
        'plan.buffer_days' => '平台套餐缓冲天数',
        'plan.keep_days' => '平台套餐冻结留底天数',
        'plan.remind_before' => '到期前提醒（天）',
        'plan.allow_stay_free' => '允许改用免费版',
        'market.retention_days' => '市场应用停用后保留天数',
        'market.trash_days' => '市场应用清除前留底天数',
        'notice.buffer_every_days' => '缓冲期每隔几天提醒',
        'notice.buffer_daily_last' => '缓冲期最后几天每天提醒',
        'notice.purge_before' => '清除前提醒（天）',
        'batch.freeze_max' => '每批最多冻结几家',
        'batch.purge_max' => '每批最多清除几家',
        'batch.approval' => '清除名单由谁放行',
        'hold.max_days' => '被挡住多少天后转人工',
    ];

    /** 列表类：[至少几个, 必须包含, 最大值] */
    private const LISTS = ['plan.remind_before' => [3, [7, 1], 90], 'notice.purge_before' => [4, [7, 1], 180]];

    /**
     * 合并到 $base 上并校验。没给的沿用 $base。
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    public static function normalize(array $in, array $base = self::DEFAULTS): array
    {
        $unknown = array_diff(array_keys($in), array_keys(self::DEFAULTS));
        if ($unknown !== []) {
            throw BillingException::invalid('RELEASE_RULE_RANGE', '不认识的设置：'.implode('、', array_map('strval', $unknown)));
        }
        $out = [];
        foreach (self::DEFAULTS as $k => $default) {
            $v = array_key_exists($k, $in) ? $in[$k] : ($base[$k] ?? $default);
            $out[$k] = match (true) {
                isset(self::LIMITS[$k]) => self::int($k, $v),
                isset(self::LISTS[$k]) => self::days($k, $v),
                $k === 'plan.allow_stay_free' => is_bool($v) ? $v : throw self::bad($k, '只能是开或关'),
                default => in_array($v, ['manual', 'auto'], true) ? $v : throw self::bad($k, '只能选人工批准或自动'),
            };
        }
        if ($out['notice.purge_before'][0] > $out['plan.keep_days']) {
            throw self::bad('notice.purge_before', '最早一次提醒不能早于冻结当天');
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<array{key: string, label: string, kind: string, before: mixed, after: mixed}>
     */
    public static function diff(array $from, array $to): array
    {
        $out = [];
        foreach (self::LABELS as $k => $label) {
            if (($from[$k] ?? null) !== ($to[$k] ?? null)) {
                $out[] = ['key' => $k, 'label' => $label, 'kind' => 'value', 'before' => $from[$k] ?? null, 'after' => $to[$k] ?? null];
            }
        }

        return $out;
    }

    private static function int(string $k, mixed $v): int
    {
        [$min, $max] = self::LIMITS[$k];
        if (! is_int($v) || $v < $min || $v > $max) {
            throw self::bad($k, "要填 {$min}～{$max} 的整数");
        }

        return $v;
    }

    /** @return list<int> 从大到小 */
    private static function days(string $k, mixed $v): array
    {
        [$count, $must, $max] = self::LISTS[$k];
        if (! is_array($v) || array_filter($v, static fn ($d): bool => ! is_int($d) || $d < 1 || $d > $max) !== []) {
            throw self::bad($k, "每一项要填 1～{$max} 的整数");
        }
        $v = array_values(array_unique($v));
        rsort($v);
        if (count($v) < $count || array_diff($must, $v) !== []) {
            throw self::bad($k, "至少 {$count} 次，并且必须有提前 ".implode(' 天和 ', $must).' 天');
        }

        return $v;
    }

    private static function bad(string $k, string $why): BillingException
    {
        return BillingException::invalid('RELEASE_RULE_RANGE', self::LABELS[$k].'：'.$why);
    }
}

<?php

namespace App\Domain\Dashboards;

/**
 * jdy2 overlay（XJ，S08-1）：看板的「统计范围」globalSettings.dataScope。
 *
 *   viewer 按查看人的数据权限；all 按全部数据。
 *   没有这个键 = 改造前就有的看板：汇总照旧按全部数据，等设计人自己来选。
 * 保存时不替老看板做决定，也不让新看板漏掉（AI 建系统、应用市场、直接调接口建的都没有这个键）。
 */
final class DashboardDataScope
{
    /**
     * @param  array<string, mixed>  $schema
     * @param  mixed  $previous  这个看板上一版的内容；null = 第一次保存
     * @return array<string, mixed>
     */
    public static function onSave(array $schema, mixed $previous): array
    {
        $settings = is_array($schema['globalSettings'] ?? null) ? $schema['globalSettings'] : [];
        $value = $settings['dataScope'] ?? null;
        if ($value !== null && ! in_array($value, ['viewer', 'all'], true)) {
            throw new \InvalidArgumentException('统计范围只能是「按查看人的数据权限」或「按全部数据」');
        }
        if ($value === null) {
            unset($settings['dataScope']);
            $before = is_array($previous) ? ($previous['globalSettings']['dataScope'] ?? null) : 'viewer';
            if ($before !== null) {
                $settings['dataScope'] = $before;
            }
        }
        if ($settings !== [] || array_key_exists('globalSettings', $schema)) {
            $schema['globalSettings'] = $settings;
        }

        return $schema;
    }
}

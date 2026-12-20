<?php

namespace App\Llm;

use App\Models\HsSetting;
use Throwable;

/**
 * 工作台「设置 → 模型」改路由不发版：hs_settings['models.stages'] = {stage: {primary, reviewer, arbiter, fallback[], effort, max_tokens}}，
 * 叠在 config/models.php 的 stages 上。只允许改到 config 里声明过的模型。
 */
final class ModelOverrides
{
    public const KEY = 'models.stages';

    /** @param array<string, mixed> $cfg  @return array<string, mixed> */
    public static function apply(array $cfg): array
    {
        try {
            $ov = HsSetting::get(self::KEY);
        } catch (Throwable) {
            return $cfg;   // 没有库 / 没迁移（测试、安装期）
        }
        if (! is_array($ov)) {
            return $cfg;
        }
        $models = array_keys((array) ($cfg['models'] ?? []));
        foreach ($ov as $stage => $patch) {
            if (! isset($cfg['stages'][$stage]) || ! is_array($patch)) {
                continue;
            }
            foreach (['primary', 'reviewer', 'arbiter'] as $role) {
                if (array_key_exists($role, $patch)) {
                    if ($patch[$role] === null || $patch[$role] === '') {
                        unset($cfg['stages'][$stage][$role]);
                    } elseif (in_array($patch[$role], $models, true)) {
                        $cfg['stages'][$stage][$role] = $patch[$role];
                    }
                }
            }
            foreach (['fallback', 'escalate'] as $list) {
                if (isset($patch[$list]) && is_array($patch[$list])) {
                    $cfg['stages'][$stage][$list] = array_values(array_filter($patch[$list], fn ($m): bool => in_array($m, $models, true)));
                }
            }
            if (isset($patch['effort']) && in_array($patch['effort'], ['low', 'medium', 'high', 'max'], true)) {
                $cfg['stages'][$stage]['effort'] = $patch['effort'];
            }
            if (isset($patch['max_tokens'])) {
                $cfg['stages'][$stage]['max_tokens'] = max(256, min(131072, (int) $patch['max_tokens']));
            }
        }

        return $cfg;
    }

    /** 校验并保存一份覆盖。 @param array<string, mixed> $stages */
    public static function save(array $stages, ?int $by, ModelRegistry $registry): array
    {
        $clean = [];
        $models = $registry->models(false);
        foreach ($stages as $stage => $patch) {
            if (! in_array($stage, $registry->stages(), true) || ! is_array($patch)) {
                continue;
            }
            $p = [];
            foreach (['primary', 'reviewer', 'arbiter'] as $role) {
                if (array_key_exists($role, $patch)) {
                    $v = $patch[$role];
                    if ($v === null || $v === '' || in_array($v, $models, true)) {
                        $p[$role] = $v === '' ? null : $v;
                    }
                }
            }
            foreach (['fallback', 'escalate'] as $list) {
                if (isset($patch[$list]) && is_array($patch[$list])) {
                    $p[$list] = array_values(array_filter($patch[$list], fn ($m): bool => in_array($m, $models, true)));
                }
            }
            if (isset($patch['effort'])) {
                $p['effort'] = $patch['effort'];
            }
            if (isset($patch['max_tokens'])) {
                $p['max_tokens'] = (int) $patch['max_tokens'];
            }
            if ($p !== []) {
                $clean[$stage] = $p;
            }
        }
        HsSetting::put(self::KEY, $clean, $by);

        return $clean;
    }
}

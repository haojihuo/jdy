<?php

namespace App\Domain\Expert;

use App\Models\AiGenSession;

/**
 * 需求理解出来的模块清单：标上归哪位专家、去掉重复的、补上子专家漏掉的。
 *
 * 模型负责取舍，归属和兜底由这里定 —— 「客户点了名的安全生产一个模块都没有」这种事不能靠运气。
 */
final class TeamModules
{
    /** 模型一个都没挑时，替这位子专家补几个核心模块 */
    private const FILL_MODULES = 6;

    /** 多专家时默认勾选的上限：再多，一次生成要跑的时间客户等不起；没勾的仍在清单里可以自己勾 */
    private const MAX_SELECTED = 28;

    /**
     * @param  array<int, array<string, mixed>>  $modules  已经规整过的模块
     * @return array<int, array<string, mixed>>
     */
    public static function arrange(AiGenSession $session, KnowledgePack $pack, array $modules): array
    {
        $roster = ExpertTeam::roster($session);

        if ($roster === []) {
            return $modules;
        }

        $names = array_column($roster, 'name', 'expert_id');
        $lead = ExpertTeam::lead($session);
        $members = ExpertTeam::members($session);
        $modules = array_map(static function (array $module) use ($pack, $names, $lead, $members): array {
            $known = self::packModule($pack, $module);
            // 单专家的包里没有 expert_id，全归主专家；蓝本里没有的新模块也由主专家统筹
            $id = $known['expert_id'] ?? null;
            $id = $members !== [] && $id !== null && isset($names[(int) $id]) ? (int) $id : $lead['expert_id'] ?? null;

            return $module + ['expert_id' => $id, 'expert_name' => $id === null ? null : $names[$id]];
        }, $modules);

        if ($members === []) {
            return $modules;
        }

        return self::capSelected($pack, self::cover($session, $pack, self::dedupe($modules)));
    }

    /**
     * 哪位子专家一个模块都没有，就补上他的核心模块。
     *
     * 需求理解时用，规划目录前也用：客户可能在答完问卷之后才把这位专家加进来。
     * 客户自己把他的模块全取消勾选的不算「没有」，不会又加回来。
     *
     * @param  array<int, array<string, mixed>>  $modules
     * @return array<int, array<string, mixed>>
     */
    public static function cover(AiGenSession $session, KnowledgePack $pack, array $modules): array
    {
        foreach (ExpertTeam::members($session) as $member) {
            if (! in_array($member['expert_id'], array_column($modules, 'expert_id'), true)) {
                $modules = [...$modules, ...self::fill($pack, $member, $modules)];
            }
        }

        return $modules;
    }

    /** @param array<string, mixed> $module */
    private static function packModule(KnowledgePack $pack, array $module): ?array
    {
        $found = $pack->module((string) ($module['key'] ?? ''));

        if ($found !== null) {
            return $found;
        }

        $name = FormConcept::fold((string) ($module['name'] ?? ''));

        foreach ($pack->modules() as $candidate) {
            if ($name !== '' && FormConcept::fold((string) ($candidate['name'] ?? '')) === $name) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $modules
     * @return array<int, array<string, mixed>>
     */
    private static function dedupe(array $modules): array
    {
        $kept = [];

        foreach ($modules as $module) {
            $name = FormConcept::fold((string) $module['name']);

            if (! isset($kept[$name])) {
                $kept[$name] = $module;

                continue;
            }

            foreach (['recommended', 'selected', 'needsApproval', 'needsPrint'] as $flag) {
                $kept[$name][$flag] = $kept[$name][$flag] || $module[$flag];
            }
        }

        return array_values($kept);
    }

    /**
     * @param  array<string, mixed>  $member
     * @param  array<int, array<string, mixed>>  $existing
     * @return array<int, array<string, mixed>>
     */
    private static function fill(KnowledgePack $pack, array $member, array $existing): array
    {
        $used = array_flip(array_map(static fn (array $m): string => (string) $m['key'], $existing));
        $own = array_values(array_filter(
            $pack->modules(),
            static fn (array $m): bool => (int) ($m['expert_id'] ?? 0) === $member['expert_id'] && ! isset($used[(string) $m['key']]),
        ));
        $core = array_values(array_filter($own, static fn (array $m): bool => ($m['priority'] ?? '') === 'core'));

        return array_map(static function (array $module) use ($pack, $member): array {
            $forms = $pack->moduleForms($module);

            return [
                'key' => (string) $module['key'],
                'name' => mb_substr((string) ($module['name'] ?? ''), 0, 30),
                'description' => mb_substr((string) ($module['purpose'] ?? ''), 0, 120),
                'recommended' => true,
                'needsApproval' => array_filter($forms, FormConcept::isFlow(...)) !== [],
                'needsPrint' => array_filter($forms, static fn (array $f): bool => ! empty($f['print_hint'])) !== [],
                'selected' => true,
                'expert_id' => $member['expert_id'],
                'expert_name' => $member['name'],
            ];
        }, array_slice($core !== [] ? $core : $own, 0, self::FILL_MODULES));
    }

    /**
     * @param  array<int, array<string, mixed>>  $modules
     * @return array<int, array<string, mixed>>
     */
    private static function capSelected(KnowledgePack $pack, array $modules): array
    {
        $over = count(array_filter($modules, static fn (array $m): bool => (bool) $m['selected'])) - self::MAX_SELECTED;

        // 从后往前收，只收非核心的；核心模块超了也照留，缺了系统不成立
        for ($i = count($modules) - 1; $i >= 0 && $over > 0; $i--) {
            if ($modules[$i]['selected'] && (self::packModule($pack, $modules[$i])['priority'] ?? '') !== 'core') {
                $modules[$i]['selected'] = false;
                $over--;
            }
        }

        return $modules;
    }
}

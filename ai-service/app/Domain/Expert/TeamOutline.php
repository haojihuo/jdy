<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Models\AiGenSession;

/**
 * 几位专家各自铺出来的目录，合成一棵树。
 *
 * 各模块是并发铺的，互相看不见；行业又不同，「客户档案」和「客户信息」这种重复比单专家时
 * 多得多。这里用规则合并，不再问模型 —— 结果可预期，也不多花一次调用。
 */
final class TeamOutline
{
    /** 其他模块的清单最多占多少字：每个模块的调用都要带一份，二十几个模块就是二十几份 */
    private const SIBLING_CHARS = 2500;

    /**
     * 各专家的模块交错排队，别让排在最后的那位等主专家全做完才开始。
     *
     * @template T
     *
     * @param  array<string, T>  $items
     * @param  callable(string): (int|null)  $owner
     * @return array<string, T>
     */
    public static function interleave(array $items, callable $owner): array
    {
        $queues = [];

        foreach ($items as $key => $item) {
            $queues[$owner((string) $key) ?? 0][] = (string) $key;
        }

        $ordered = [];

        while ($queues !== []) {
            foreach ($queues as $id => $keys) {
                $key = array_shift($keys);
                $ordered[$key] = $items[$key];

                if ($keys === []) {
                    unset($queues[$id]);
                } else {
                    $queues[$id] = $keys;
                }
            }
        }

        return $ordered;
    }

    /**
     * 别的模块有什么。本专家自己的几个模块给到表单名（最容易互相重复的就是它们），
     * 其他专家的只给模块名，再单独列出几位专家共用的资料表。
     *
     * @param  array<string, array{name: string, form_names: array<int, string>, expert_id?: int|null}>  $targets
     */
    public static function siblingsText(array $targets, string $selfKey, KnowledgePack $pack): string
    {
        $names = [];
        $details = [];
        $self = $targets[$selfKey]['expert_id'] ?? null;

        foreach ($pack->sharedForms() as $shared) {
            // 这张表留到以后再加时不能提：模型会去关联一张没有的表
            if ($shared['module'] !== $selfKey && in_array($shared['name'], $targets[$shared['module']]['form_names'] ?? [], true)) {
                $names[] = '- 【整套系统共用】'.$shared['name'].'：由「'.$targets[$shared['module']]['name'].'」模块建，本模块要用时关联它，不要再建一张';
            }
        }

        foreach ($targets as $key => $target) {
            if ($key === $selfKey) {
                continue;
            }

            $names[] = '- '.$target['name'].'（'.$key.'）';

            if (($target['expert_id'] ?? null) === $self && $target['form_names'] !== []) {
                $details[] = '- 「'.$target['name'].'」已负责：'.implode('、', $target['form_names']);
            }
        }

        $text = implode("\n", $names);

        foreach ($details as $line) {
            if (mb_strlen($text) + mb_strlen($line) >= self::SIBLING_CHARS) {
                break;
            }

            $text .= "\n".$line;
        }

        return mb_substr($text, 0, self::SIBLING_CHARS);
    }

    /**
     * 一个模块没铺出来时，直接用专家蓝本里的表单清单顶上。蓝本里没有这个模块就返回空。
     *
     * @param  array<int, array<string, mixed>>  $forms  第一期里这个模块的蓝本表单
     * @return array<int, array<string, mixed>>
     */
    public static function fromPack(array $forms, string $moduleKey, string $moduleName): array
    {
        if ($forms === []) {
            return [];
        }

        $group = 'grp_'.$moduleKey;
        $columns = [['key' => $group, 'name' => $moduleName, 'node_type' => 'group', 'parent_key' => null]];

        foreach ($forms as $form) {
            $columns[] = [
                'key' => (string) $form['key'],
                'name' => (string) ($form['name'] ?? ''),
                'node_type' => FormConcept::isFlow($form) ? 'flow_form' : 'form',
                'parent_key' => $group,
                'module' => $moduleKey,
                'purpose' => (string) ($form['purpose'] ?? ''),
                'needsPrint' => ! empty($form['print_hint']),
            ];
        }

        return $columns;
    }

    /**
     * 合并各模块的栏目：不同专家建了同一张表的只留一张，不同模块撞了 key 的改名。
     *
     * @param  array<string, array<int, array<string, mixed>>>  $byModule  module key => 该模块的栏目，按模块清单的顺序
     * @return array{columns: array<int, array<string, mixed>>, shared: array<int, array{name: string, module: string, aliases: array<int, string>, used_by: array<int, string>}>, merged_modules: array<string, string>}
     */
    public static function merge(AiGenSession $session, Blueprint $blueprint, KnowledgePack $pack, array $byModule): array
    {
        $owners = array_column($blueprint->modules(), 'expert_id', 'key');
        $leadId = ExpertTeam::lead($session)['expert_id'] ?? null;
        $forms = [];
        $usedKeys = [];

        foreach ($byModule as $moduleKey => $columns) {
            $byModule[$moduleKey] = $columns = self::uniqueKeys($columns, (string) $moduleKey, $usedKeys);

            foreach ($columns as $i => $column) {
                if (self::isGroup($column)) {
                    continue;
                }

                $packForm = $pack->formByKeyOrName('', (string) ($column['name'] ?? ''));
                $owner = $owners[$moduleKey] ?? null;
                $forms[] = [
                    'module' => (string) $moduleKey,
                    'index' => $i,
                    'expert_id' => $owner,
                    'column' => $column,
                    // 蓝本说好由这个模块建的优先，其次主专家的
                    'rank' => $packForm !== null && in_array($packForm, $pack->moduleForms($pack->module((string) $moduleKey) ?? []), true)
                        ? 0
                        : ($owner !== null && $owner === $leadId ? 1 : 2),
                ];
            }
        }

        $shared = [];
        $dropped = [];

        foreach ($forms as $a => $form) {
            if (isset($dropped[$a])) {
                continue;
            }

            $same = [$a];

            for ($b = $a + 1, $n = count($forms); $b < $n; $b++) {
                // 同一位专家自己的重名照旧只提示：他可能确实要两张
                // 复测 F12（HK12）：同一位专家在两个模块里建了名字一模一样的表（「出库管理」「库存台账与流水」各一张「出库单」）也合并
                $twin = $forms[$b]['module'] !== $form['module'] && trim((string) ($forms[$b]['column']['name'] ?? '')) !== ''
                    && trim((string) ($forms[$b]['column']['name'] ?? '')) === trim((string) ($form['column']['name'] ?? ''));
                if (! isset($dropped[$b]) && ($forms[$b]['expert_id'] !== $form['expert_id'] || $twin) && FormConcept::same($form['column'], $forms[$b]['column'])) {
                    $same[] = $b;
                }
            }

            if (count($same) === 1) {
                continue;
            }

            usort($same, static fn (int $x, int $y): int => [$forms[$x]['rank'], $x] <=> [$forms[$y]['rank'], $y]);
            $keep = array_shift($same);
            $record = ['name' => (string) $forms[$keep]['column']['name'], 'module' => $forms[$keep]['module'], 'aliases' => [], 'used_by' => []];

            foreach ($same as $lost) {
                $dropped[$lost] = $keep;
                $record['aliases'][] = (string) ($forms[$lost]['column']['name'] ?? '');
                $record['aliases'][] = (string) ($forms[$lost]['column']['key'] ?? '');
                $record['used_by'][] = $forms[$lost]['module'];

                if (FormConcept::isFlow($forms[$lost]['column'])) {
                    $byModule[$forms[$keep]['module']][$forms[$keep]['index']]['node_type'] = 'flow_form';
                }

                unset($byModule[$forms[$lost]['module']][$forms[$lost]['index']]);
            }

            $record['aliases'] = array_values(array_unique(array_filter($record['aliases'])));
            $record['used_by'] = array_values(array_unique($record['used_by']));
            $shared[] = $record;
        }

        $mergedModules = [];

        foreach ($dropped as $lost => $keep) {
            $module = $forms[$lost]['module'];

            if (array_filter($byModule[$module], static fn (array $c): bool => ! self::isGroup($c)) === []) {
                $mergedModules[$module] = $forms[$keep]['module'];
            }
        }

        return [
            'columns' => array_merge(...array_map('array_values', array_values($byModule))),
            'shared' => $shared,
            'merged_modules' => $mergedModules,
        ];
    }

    /**
     * 给规整后的目录写上每张表单归哪位专家。没有专家时原样返回。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $previous  上一版目录：人工编辑时用来认出原来的归属
     * @return array<int, array<string, mixed>>
     */
    public static function tag(AiGenSession $session, Blueprint $blueprint, array $columns, array $previous = []): array
    {
        $roster = ExpertTeam::roster($session);

        if ($roster === []) {
            return $columns;
        }

        $known = array_flip(array_column($roster, 'expert_id'));
        $modules = array_column($blueprint->modules(), 'expert_id', 'key');
        $before = array_column($previous, null, 'key');
        $lead = ExpertTeam::lead($session)['expert_id'] ?? null;

        foreach ($columns as $i => $column) {
            if (! in_array($column['node_type'] ?? '', ['form', 'flow_form'], true)) {
                continue;
            }

            $module = (string) ($column['module'] ?? '');
            $old = $before[$column['key'] ?? ''] ?? null;
            $owner = $old !== null && ($old['module'] ?? '') === $module ? ($old['expert_id'] ?? null) : null;
            $owner ??= $modules[$module] ?? null;
            $columns[$i]['expert_id'] = $owner !== null && isset($known[(int) $owner]) ? (int) $owner : $lead;
        }

        return $columns;
    }

    /**
     * 合并记录换成目录里真实的 key，存进蓝图给后面几步用。
     *
     * @param  array<int, array<string, mixed>>  $shared
     * @param  array<int, array<string, mixed>>  $columns
     * @return array<int, array<string, mixed>>
     */
    public static function sharedForms(array $shared, KnowledgePack $pack, array $columns): array
    {
        $result = [];

        foreach ($pack->sharedForms() as $item) {
            $shared[] = [
                'name' => $item['name'],
                'module' => $item['module'],
                'aliases' => [$item['key'], ...$item['aliases']],
                'used_by' => array_column($item['used_by'], 'module'),
            ];
        }

        foreach ($shared as $item) {
            foreach ($columns as $column) {
                if (! in_array($column['node_type'] ?? '', ['form', 'flow_form'], true) || ! FormConcept::same($column, ['name' => $item['name']])) {
                    continue;
                }

                $key = (string) $column['key'];
                $result[$key] ??= ['key' => $key, 'name' => (string) $column['name'], 'expert_id' => $column['expert_id'] ?? null, 'used_by' => [], 'aliases' => []];
                $result[$key]['used_by'] = array_values(array_unique([...$result[$key]['used_by'], ...$item['used_by']]));
                $result[$key]['aliases'] = array_values(array_diff(array_unique([...$result[$key]['aliases'], ...$item['aliases']]), [$key, $column['name']]));

                break;
            }
        }

        return array_values($result);
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<string, true>  $used
     * @return array<int, array<string, mixed>>
     */
    private static function uniqueKeys(array $columns, string $moduleKey, array &$used): array
    {
        $map = [];

        foreach ($columns as $column) {
            $key = trim((string) ($column['key'] ?? ''));

            if ($key !== '' && isset($used[$key])) {
                $map[$key] = $key.'_'.$moduleKey;
            }
        }

        foreach ($columns as $i => $column) {
            foreach (['key', 'parent_key', 'parentKey'] as $attribute) {
                $value = is_string($column[$attribute] ?? null) ? trim($column[$attribute]) : '';

                if (isset($map[$value])) {
                    $columns[$i][$attribute] = $map[$value];
                }
            }
        }

        foreach ($columns as $column) {
            $used[trim((string) ($column['key'] ?? ''))] = true;
        }

        return $columns;
    }

    /** @param array<string, mixed> $column */
    private static function isGroup(array $column): bool
    {
        return strtolower(trim((string) ($column['node_type'] ?? $column['nodeType'] ?? 'form'))) === 'group';
    }
}

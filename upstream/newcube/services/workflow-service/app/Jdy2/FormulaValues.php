<?php

namespace App\Jdy2;

/**
 * jdy2 overlay 新增文件（XI 公式核对）：审批条件用服务端核对过的公式值。
 *
 * 表单服务在「拦截」模式下，把公式字段该用的值和核对不了的字段放进 field_map 的 formula 一项（见 forms-service App\Jdy2Formula\FormulaGate）：
 *   values      主表字段 id => 按当前数据算出的值（只列和表单里存的不一样的）
 *   rows        子表字段 id => 行号 => 列字段 id => 值
 *   unverified  服务端算不准的字段 id
 * 没有这一项（开关没开、老单子）时行为和以前一样。
 */
final class FormulaValues
{
    public const REASON = 'formula_unverified';

    /** 表单服务同步快照时，在 form_data 里用这个键带过来 */
    public const SYNC_KEY = '_jdy2_formula';

    /**
     * 把核对过的值盖到表单数据上，只在内存里用，不写库。
     *
     * @param  array<string, mixed>  $formData
     * @param  array<string, mixed>  $map
     * @return array<string, mixed>
     */
    public static function overlay(array $formData, array $map): array
    {
        $f = is_array($map['formula'] ?? null) ? $map['formula'] : [];
        if ($f === []) {
            return $formData;
        }
        $codes = is_array($map['codes'] ?? null) ? $map['codes'] : [];
        $subforms = is_array($map['subforms'] ?? null) ? $map['subforms'] : [];
        $code = static fn (string $id): string => is_string($codes[$id] ?? null) && trim($codes[$id]) !== '' ? trim($codes[$id]) : $id;
        foreach ((array) ($f['values'] ?? []) as $id => $v) {
            $formData[$code((string) $id)] = $v;
        }
        foreach ((array) ($f['rows'] ?? []) as $sf => $rows) {
            foreach ((array) $rows as $i => $row) {
                foreach ((array) $row as $id => $v) {
                    if (is_array($formData['_subforms'][$sf][$i] ?? null)) {
                        $formData['_subforms'][$sf][$i][$code((string) $id)] = $v;
                    }
                }
            }
        }
        foreach ((array) ($f['unverified'] ?? []) as $id) {
            $id = (string) $id;
            $sf = $subforms[$id] ?? null;
            if ($sf === null) {
                $formData[$code($id)] = new UnverifiedValue;

                continue;
            }
            foreach (array_keys((array) ($formData['_subforms'][$sf] ?? [])) as $i) {
                if (is_array($formData['_subforms'][$sf][$i])) {
                    $formData['_subforms'][$sf][$i][$code($id)] = new UnverifiedValue;
                }
            }
        }

        return $formData;
    }

    /** 条件用到了核对不了的值：不能猜，交给上层按「没有一条符合」处理（提交时拒绝，流转中暂停） */
    public static function assertVerified(mixed $actual): void
    {
        if ($actual instanceof UnverifiedValue) {
            throw new NoBranchMatched('审批条件用到的公式字段，服务端没有办法核对');
        }
    }

    /**
     * 审批人改了字段：换成新算的；没有带（表单服务的开关关了）就去掉旧的，免得一直用过时的值。
     *
     * @param  array<string, mixed>  $map
     * @param  array<string, mixed>  $formData  取走 SYNC_KEY
     * @return array<string, mixed>
     */
    public static function fromSync(array $map, array &$formData): array
    {
        $f = $formData[self::SYNC_KEY] ?? null;
        unset($formData[self::SYNC_KEY], $map['formula']);
        if (is_array($f)) {
            $map['formula'] = $f;
        }

        return $map;
    }

    /**
     * 这个条件节点用到的、核对不了的字段 id。
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    public static function unverifiedIn(object $instance, array $node): array
    {
        $map = json_decode((string) ($instance->field_map ?? ''), true);
        $ids = array_map('strval', is_array($map) ? (array) ($map['formula']['unverified'] ?? []) : []);
        if ($ids === []) {
            return [];
        }
        $used = [];
        foreach ((array) ($node['branches'] ?? []) as $b) {
            foreach ((array) ($b['condition']['rules'] ?? []) as $rule) {
                $used[] = (string) ($rule['fieldId'] ?? '');
            }
        }

        return array_values(array_intersect($ids, $used));
    }

    /** @param array<string, mixed> $node */
    public static function message(array $node): string
    {
        return '审批流程里'.BranchCoverage::label($node).'的条件用到了一个公式字段，服务端没有办法核对它的值，不能决定交给谁审批。请联系管理员修改这个公式或审批条件';
    }
}

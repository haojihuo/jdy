<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldCodeGenerator;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use Throwable;

/**
 * 新单据的「预计填写项」：只给原型看，不落蓝图（计划模式真实试用 S1）。
 *
 * 方案里新建单据（add_form）再给它加的项（add_field），试应用时补丁器只记进单据说明，
 * 真正的填写项要等同意后流水线生成。原型要画出来、标「预计」，连线也要有（复查单从整改单里选），
 * 所以这里按方案的 add_field 在候选蓝图的副本上先搭出来，只用于比对和引用索引。
 * candidate_json 存的仍是补丁器的结果。
 */
final class PlannedFields
{
    /** @param list<array<string, mixed>> $ops 方案的操作 */
    public static function apply(Blueprint $candidate, Blueprint $base, array $ops): Blueprint
    {
        $baseForms = [];
        foreach ($base->formColumns() as $c) {
            $baseForms[(string) ($c['key'] ?? '')] = true;
        }
        $specs = [];
        foreach ($ops as $op) {
            if (! is_array($op) || ($op['op'] ?? '') !== 'add_field' || ! is_array($op['field'] ?? null)) {
                continue;
            }
            $key = (string) ($op['formKey'] ?? '');
            if ($key === '' || isset($baseForms[$key]) || ($op['parentFieldId'] ?? null) !== null) {
                continue;
            }
            $specs[$key][] = $op['field'];
        }
        if ($specs === []) {
            return $candidate;
        }

        $names = [];
        foreach ($candidate->formColumns() as $c) {
            $names[(string) ($c['key'] ?? '')] = (string) ($c['name'] ?? '');
        }
        $out = $candidate;
        foreach ($specs as $key => $list) {
            if (! isset($names[$key]) || $candidate->fields($key) !== []) {
                continue;
            }
            try {
                $fields = (new FieldNormalizer)->normalize($list, new FieldCodeGenerator)['fields'];
            } catch (Throwable) {
                continue;
            }
            if ($fields === []) {
                continue;
            }
            $out = $out->with('forms.'.$key, FormDocumentFactory::make($names[$key], self::rekey($fields)));
        }

        return $out;
    }

    /**
     * 带值规则的源头或去处删了：落地后流水线「打通关联」会把它清掉，那一项变成手填。
     * 原型照落地后的样子画（不再写「从某单自动带出」），清掉的规则记下边 id，PlanDiff 不把它当成模型自己改掉的引用。
     *
     * @return array{0: Blueprint, 1: list<string>}
     */
    public static function withoutDeadCarries(Blueprint $candidate, Blueprint $base): array
    {
        $ids = [];
        foreach ($candidate->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            $ids[$key] = [];
            foreach ($candidate->fields($key) as $f) {
                $ids[$key][(string) ($f['id'] ?? '')] = true;
            }
        }
        // 只清「原来确有这一项、这次删掉了」的；还没回填成字段 id 的中间态规则不动
        $was = [];
        foreach ($base->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            foreach ($base->fields($key) as $f) {
                $was[$key][(string) ($f['id'] ?? '')] = true;
            }
        }
        $out = $candidate;
        $dead = [];
        foreach ($ids as $formKey => $own) {
            $fields = $candidate->fields($formKey);
            $changed = false;
            foreach ($fields as $i => $f) {
                $settings = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                $target = (string) ($settings['__targetFormKey'] ?? '');
                if (($f['type'] ?? '') !== 'select_data' || $target === '' || ! is_array($settings['mappingRules'] ?? null) || ! isset($ids[$target])) {
                    continue;
                }
                $keep = [];
                foreach ($settings['mappingRules'] as $rule) {
                    $src = is_array($rule) ? (string) ($rule['sourceFieldId'] ?? '') : '';
                    $dst = is_array($rule) ? (string) ($rule['targetFieldId'] ?? '') : '';
                    $srcGone = ! isset($ids[$target][$src]) && isset($was[$target][$src]);
                    $dstGone = ! isset($own[$dst]) && isset($was[$formKey][$dst]);
                    if ($src !== '' && $dst !== '' && ($srcGone || $dstGone)) {
                        $dead[] = ReferenceIndex::edgeId(['kind' => 'carry', 'user' => ['form' => $formKey, 'field' => $dst], 'target' => ['form' => $target, 'field' => $src]]);

                        continue;
                    }
                    $keep[] = $rule;
                }
                if (count($keep) !== count($settings['mappingRules'])) {
                    $fields[$i]['specialSettings']['mappingRules'] = $keep;
                    $changed = true;
                }
            }
            if ($changed) {
                $out = $out->with('forms.'.$formKey.'.fieldSchema', $fields);
            }
        }

        return [$out, $dead];
    }

    /** @param list<array> $fields @return list<array> */
    private static function rekey(array $fields): array
    {
        $map = [];
        foreach ($fields as $i => $f) {
            $map[(string) ($f['id'] ?? $i)] = 'fld_'.($i + 1);
        }
        foreach ($fields as $i => $f) {
            $fields[$i]['id'] = $map[(string) ($f['id'] ?? $i)];
            $parent = $f['parentId'] ?? null;
            if (is_string($parent) && isset($map[$parent])) {
                $fields[$i]['parentId'] = $map[$parent];
            }
        }

        return $fields;
    }
}

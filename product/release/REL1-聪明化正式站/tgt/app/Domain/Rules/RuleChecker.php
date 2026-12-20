<?php

namespace App\Domain\Rules;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 生成规则的机检（契约 17 · A7）。
 *
 * 只检能确定判断的：名称长度 / 前后缀 / 禁用字符 / 禁用词、必带字段、字段类型、审批级数、看板数量、自定义页面数量。
 * 一条违规 = {rule_id, rule_title, type, mandatory, column_key, message}。
 * 调用方决定怎么用：字段阶段第一次违规回灌给模型修一次（FieldsService），之后仍违规的在预检里标黄（GenerationRulesCheck）。
 */
final class RuleChecker
{
    /** 字段里没有取值的控件，不参与「必带字段」「字段类型」的判断 */
    private const LAYOUT_TYPES = ['divider', 'description', 'grid', 'tabs'];

    /**
     * 一张表单的字段是否合规。
     *
     * @param  list<array<string, mixed>>  $rules
     * @param  array<int, array<string, mixed>>  $fields  扁平字段（label / type / parentId）
     * @return list<array<string, mixed>>
     */
    public static function checkForm(array $rules, string $columnKey, string $formName, string $nodeType, array $fields): array
    {
        $out = [];
        $top = array_values(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) === null && ! in_array((string) ($f['type'] ?? ''), self::LAYOUT_TYPES, true)));
        $all = array_values(array_filter($fields, static fn (array $f): bool => ! in_array((string) ($f['type'] ?? ''), self::LAYOUT_TYPES, true)));

        foreach ($rules as $rule) {
            if (! RuleTypes::checkable($rule)) {
                continue;
            }
            $p = $rule['params'];
            switch ($rule['type']) {
                case RuleTypes::REQUIRED_FIELD:
                    $applies = $p['applies_to'] ?? 'all';
                    if ($applies !== 'all' && $applies !== $nodeType) {
                        break;
                    }
                    if (isset($p['form_name_contains']) && ! str_contains($formName, $p['form_name_contains'])) {
                        break;
                    }
                    $hit = null;
                    foreach ($top as $f) {
                        if (trim((string) ($f['label'] ?? '')) === $p['label']) {
                            $hit = $f;
                            break;
                        }
                    }
                    if ($hit === null) {
                        $out[] = self::violation($rule, $columnKey, "表单「{$formName}」缺少必带字段「{$p['label']}」。");
                    } elseif (isset($p['field_type']) && (string) ($hit['type'] ?? '') !== $p['field_type']) {
                        $out[] = self::violation($rule, $columnKey, "表单「{$formName}」的「{$p['label']}」应为 {$p['field_type']} 类型，现在是 ".($hit['type'] ?? '?').'。');
                    }
                    break;
                case RuleTypes::FIELD_TYPE:
                    foreach ($all as $f) {
                        $label = (string) ($f['label'] ?? '');
                        if ($label !== '' && str_contains($label, $p['label_contains']) && (string) ($f['type'] ?? '') !== $p['field_type'] && (string) ($f['type'] ?? '') !== 'subform') {
                            $out[] = self::violation($rule, $columnKey, "表单「{$formName}」的字段「{$label}」应为 {$p['field_type']} 类型，现在是 ".($f['type'] ?? '?').'。');
                        }
                    }
                    break;
                case RuleTypes::NAMING:
                    if (($p['target'] ?? 'form') === 'field') {
                        foreach ($all as $f) {
                            $msg = self::nameProblem((string) ($f['label'] ?? ''), $p);
                            if ($msg !== null) {
                                $out[] = self::violation($rule, $columnKey, "表单「{$formName}」的字段「{$f['label']}」{$msg}。");
                            }
                        }
                    }
                    break;
                case RuleTypes::FORBIDDEN:
                    if (in_array('field', $p['targets'] ?? [], true)) {
                        foreach ($all as $f) {
                            $word = self::forbiddenWord((string) ($f['label'] ?? ''), $p['words']);
                            if ($word !== null) {
                                $out[] = self::violation($rule, $columnKey, "表单「{$formName}」的字段「{$f['label']}」含禁用词「{$word}」。");
                            }
                        }
                    }
                    break;
            }
        }

        return $out;
    }

    /**
     * 目录（系统名 + 表单名）是否合规。
     *
     * @param  list<array<string, mixed>>  $rules
     * @param  array<int, array<string, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    public static function checkOutline(array $rules, string $appName, array $columns): array
    {
        $out = [];
        foreach ($rules as $rule) {
            if (! RuleTypes::checkable($rule)) {
                continue;
            }
            $p = $rule['params'];
            if ($rule['type'] === RuleTypes::NAMING && in_array($p['target'] ?? 'form', ['form', 'app'], true)) {
                if (($p['target'] ?? 'form') === 'app') {
                    $msg = self::nameProblem($appName, $p);
                    if ($msg !== null) {
                        $out[] = self::violation($rule, null, "系统名「{$appName}」{$msg}。");
                    }

                    continue;
                }
                foreach ($columns as $c) {
                    if (! in_array((string) ($c['node_type'] ?? ''), ['form', 'flow_form'], true)) {
                        continue;
                    }
                    $msg = self::nameProblem((string) ($c['name'] ?? ''), $p);
                    if ($msg !== null) {
                        $out[] = self::violation($rule, (string) ($c['key'] ?? ''), "表单名「{$c['name']}」{$msg}。");
                    }
                }
            }
            if ($rule['type'] === RuleTypes::FORBIDDEN) {
                if (in_array('app', $p['targets'] ?? [], true) && ($w = self::forbiddenWord($appName, $p['words'])) !== null) {
                    $out[] = self::violation($rule, null, "系统名「{$appName}」含禁用词「{$w}」。");
                }
                if (in_array('form', $p['targets'] ?? [], true)) {
                    foreach ($columns as $c) {
                        if (($w = self::forbiddenWord((string) ($c['name'] ?? ''), $p['words'])) !== null) {
                            $out[] = self::violation($rule, (string) ($c['key'] ?? ''), "栏目「{$c['name']}」含禁用词「{$w}」。");
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * 整份蓝图：目录 + 每张表单 + 审批流级数 + 看板数量 + 自定义页面数量。
     *
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    public static function checkBlueprint(array $rules, Blueprint $blueprint, int $customPages = 0): array
    {
        $out = self::checkOutline($rules, $blueprint->appName(), $blueprint->columns());

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $blueprint->fields($key);
            if ($key === '' || $fields === []) {
                continue;
            }
            array_push($out, ...self::checkForm($rules, $key, (string) ($column['name'] ?? $key), (string) ($column['node_type'] ?? 'form'), $fields));
        }

        $flows = [];
        foreach ($blueprint->approvalFlows() as $flow) {
            $flows[(string) ($flow['__columnKey'] ?? '')] = $flow;
        }

        foreach ($rules as $rule) {
            if (! RuleTypes::checkable($rule)) {
                continue;
            }
            $p = $rule['params'];
            if ($rule['type'] === RuleTypes::FLOW) {
                $min = (int) ($p['min_approval_nodes'] ?? 2);
                foreach ($blueprint->flowFormColumns() as $column) {
                    $key = (string) ($column['key'] ?? '');
                    $hasField = false;
                    foreach ($blueprint->fields($key) as $f) {
                        if (str_contains((string) ($f['label'] ?? ''), $p['field_label_contains'])) {
                            $hasField = true;
                            break;
                        }
                    }
                    if (! $hasField) {
                        continue;
                    }
                    $nodes = self::approvalDepth(is_array($flows[$key]['flow']['nodes'] ?? null) ? $flows[$key]['flow']['nodes'] : []);
                    if ($nodes < $min) {
                        $out[] = self::violation($rule, $key, "流程表单「{$column['name']}」有「{$p['field_label_contains']}」字段，审批流最多只有 {$nodes} 级审批，规则要求至少 {$min} 级。");
                    }
                }
            }
            if ($rule['type'] === RuleTypes::DASHBOARD) {
                $dashboards = $blueprint->dashboards();
                $charts = 0;
                foreach ($dashboards as $d) {
                    foreach ((array) ($d['widgets'] ?? []) as $w) {
                        if (in_array((string) ($w['kind'] ?? ''), ['bar', 'line', 'pie'], true)) {
                            $charts++;
                        }
                    }
                }
                if (isset($p['min_dashboards']) && count($dashboards) < $p['min_dashboards']) {
                    $out[] = self::violation($rule, null, '仪表盘只有 '.count($dashboards)." 个，规则要求至少 {$p['min_dashboards']} 个。");
                }
                if (isset($p['min_charts']) && $charts < $p['min_charts']) {
                    $out[] = self::violation($rule, null, "图表只有 {$charts} 张，规则要求至少 {$p['min_charts']} 张。");
                }
            }
            if ($rule['type'] === RuleTypes::CUSTOM_PAGE) {
                if (! empty($p['disallow']) && $customPages > 0) {
                    $out[] = self::violation($rule, null, "规则不允许使用自定义页面，现在有 {$customPages} 个。");
                } elseif (isset($p['max_pages']) && $customPages > $p['max_pages']) {
                    $out[] = self::violation($rule, null, "自定义页面有 {$customPages} 个，规则要求不超过 {$p['max_pages']} 个。");
                }
            }
        }

        return $out;
    }

    /** 违规清单写成回灌给模型的一段话 */
    public static function repairText(array $violations): string
    {
        $lines = ['你的输出违反了下面的生成规则，请在原输出基础上修正（只改这些地方，其余保持不变）：'];
        foreach ($violations as $v) {
            $lines[] = '- 「'.$v['rule_title'].'」：'.$v['message'];
        }

        return implode("\n", $lines);
    }

    /** 审批流的最多审批级数（条件分支取最长的一支） */
    public static function approvalDepth(array $nodes): int
    {
        $depth = 0;
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            if ($type === 'approval') {
                $depth++;
            } elseif ($type === 'condition') {
                $max = 0;
                foreach ((array) ($node['branches'] ?? []) as $branch) {
                    $max = max($max, self::approvalDepth(is_array($branch['children'] ?? null) ? $branch['children'] : []));
                }
                $depth += $max;
            }
        }

        return $depth;
    }

    private static function nameProblem(string $name, array $p): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        if (isset($p['max_length']) && mb_strlen($name) > $p['max_length']) {
            return "超过 {$p['max_length']} 个字";
        }
        if (isset($p['prefix']) && ! str_starts_with($name, $p['prefix'])) {
            return "没有以「{$p['prefix']}」开头";
        }
        if (isset($p['suffix']) && ! str_ends_with($name, $p['suffix'])) {
            return "没有以「{$p['suffix']}」结尾";
        }
        if (isset($p['forbid_chars'])) {
            foreach (mb_str_split($p['forbid_chars']) as $ch) {
                if (trim($ch) !== '' && str_contains($name, $ch)) {
                    return "含禁用字符「{$ch}」";
                }
            }
        }

        return null;
    }

    /** @param list<string> $words */
    private static function forbiddenWord(string $text, array $words): ?string
    {
        foreach ($words as $w) {
            if ($w !== '' && mb_stripos($text, $w) !== false) {
                return $w;
            }
        }

        return null;
    }

    private static function violation(array $rule, ?string $columnKey, string $message): array
    {
        return [
            'rule_id' => (int) $rule['id'],
            // 平台规则的内容不给企业看（契约 30 · 2.7）：只说是平台要求，哪里不符合写在 message 里
            'rule_title' => ($rule['scope'] ?? '') === 'platform' ? '平台统一要求' : (string) $rule['title'],
            'type' => (string) $rule['type'],
            'mandatory' => $rule['scope'] === 'company' || (bool) $rule['mandatory'],
            'column_key' => $columnKey,
            'message' => $message,
        ];
    }
}

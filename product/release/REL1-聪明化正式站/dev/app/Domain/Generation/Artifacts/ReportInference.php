<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 建系统时按表单字段推断「这张单据值得看哪几个数」（W2，纯规则，不调模型）。
 *
 * 以前通用模式只出「按某个下拉数条数（有金额再加合计）」，专家包外的表单一张报表都没有。现在每张业务单据按它真有的字段推：
 *  - 分组：部门、等级 / 级别、类型 / 类别（最多两项，等级 × 部门这种老板最常问的）；
 *  - 度量：条数；金额合计（金额、费用、损失、投入）；时长平均（学时、工时、用时）；得分 / 合格率平均；
 *    两个日期之间的天数平均（发现 → 整改完成、报修 → 完工）；超期率（状态里有超期 / 逾期 / 延期）、闭环率（已闭环 / 已完成）；
 *  - 趋势：有业务日期的单据按月看条数（和金额）；
 *  - 到期预警：有到期日 / 有效期 / 复审日期的台账，列出 60 天内到期（含已过期）的。
 * 成本：零模型调用。产物阶段那一次模型调用从菜单里挑（菜单里就有这些推断），模型没挑时按规则全铺（ArtifactsService 的兜底）。
 */
final class ReportInference
{
    private const MONEY = '/金额|费用|损失|投入|成本|价款|货款|总价|罚款|奖金|款$/u';

    private const DURATION = '/学时|工时|时长|用时|耗时|小时|天数/u';

    private const SCORE = '/得分|分数|成绩|评分|合格率|满意度/u';

    private const DUE_WORDS = '到期|有效期|复审|下次|届满|截止';

    private const DUE = '/'.self::DUE_WORDS.'/u';

    private const LEVEL = '/等级|级别/u';

    private const TYPE = '/类型|类别|种类|分类/u';

    private const OVERDUE = ['超期', '逾期', '延期', '过期', '超时'];

    private const CLOSED = ['已闭环', '已完成', '已关闭', '已办结', '验收通过', '已整改', '已处理'];

    /**
     * 一张表单推出来的报表（0~3 张），code 稳定（按表单 key + 用途），同一份蓝图重推结果一样。
     *
     * @return array<string, array<string, mixed>> code => 版式
     */
    public static function forForm(Blueprint $blueprint, array $column, int $priority, string $prefix = 'generic_'): array
    {
        $key = (string) ($column['key'] ?? '');
        $formName = (string) ($column['name'] ?? $key);
        $fields = $blueprint->fields($key);
        $top = array_values(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) === null && (string) ($f['code'] ?? '') !== ''));

        if ($key === '' || $top === []) {
            return [];
        }

        $stem = self::stem($formName);
        $out = [];
        $hash = substr(sha1($key), 0, 10);

        // ---- 主报表：按 1~2 项分组，算条数和这张单据真有的那几个数 ----
        $dims = self::dimensions($top);
        $measures = self::measures($top);

        if ($dims !== []) {
            $labels = array_map(static fn (array $f): string => ReportDraft::clean((string) $f['label']), $dims);
            $name = mb_substr($stem.'按'.implode('和', $labels).'统计', 0, 30);
            $spec = [
                'dimensions' => array_map(static fn (array $f): array => ['field' => (string) $f['code']], $dims),
                'measures' => array_merge([['func' => 'count', 'as' => $stem !== '' && mb_strlen($stem) <= 6 ? $stem.'数' : '记录数']], $measures),
            ];
            $def = self::compile($prefix.$hash, $name, $key, $formName, $spec, $fields, $priority, 'report');

            if ($def !== null) {
                $def['description'] = '按「'.implode('」×「', $labels).'」统计《'.$formName.'》：'.implode('、', ReportSpec::describe(['data' => self::preview($def, $fields, $key, $formName)])['measures']).'（按表单字段自动推断）。';
                $out[$prefix.$hash] = $def;
            }
        }

        // ---- 到期预警：台账上有到期日 ----
        $due = self::first($top, static fn (array $f): bool => self::isDate($f) && preg_match(self::DUE, (string) $f['label']) === 1);

        if ($due !== null) {
            $show = array_slice(array_values(array_filter($top, static fn (array $f): bool => in_array((string) $f['type'], ['serial_number', 'input_text', 'member_picker', 'department_picker', 'select', 'radio'], true)
                && preg_match('/备注|说明|描述|地址|电话|身份证/u', (string) $f['label']) !== 1)), 0, 5);
            $spec = ['expiry' => ['field' => (string) $due['code'], 'days' => 60], 'show' => array_map(static fn (array $f): string => (string) $f['code'], $show)];
            $def = self::compile($prefix.$hash.'_due', mb_substr($stem.'到期预警', 0, 30), $key, $formName, $spec, $fields, $priority + 1, 'alert');

            if ($def !== null) {
                $def['description'] = '列出「'.ReportDraft::clean((string) $due['label']).'」在 60 天内到期（含已过期）的《'.$formName.'》（按表单字段自动推断）。';
                $out[$prefix.$hash.'_due'] = $def;
            }
        }

        // ---- 月度趋势：业务单据有业务日期 ----
        $date = self::first($top, static fn (array $f): bool => self::isDate($f) && preg_match('/'.self::DUE_WORDS.'|完成|结束|验收/u', (string) $f['label']) !== 1);

        if ($date !== null && (($column['node_type'] ?? '') === 'flow_form' || $measures !== [])) {
            $money = self::first($top, static fn (array $f): bool => (string) $f['type'] === 'number' && preg_match(self::MONEY, (string) $f['label']) === 1);
            $spec = [
                'dimensions' => [['field' => (string) $date['code'], 'grain' => 'month']],
                'measures' => array_values(array_filter([
                    ['func' => 'count', 'as' => $stem !== '' && mb_strlen($stem) <= 6 ? $stem.'数' : '记录数'],
                    $money !== null ? ['func' => 'sum', 'field' => (string) $money['code']] : null,
                ])),
            ];
            $def = self::compile($prefix.$hash.'_trend', mb_substr($stem.'月度趋势', 0, 30), $key, $formName, $spec, $fields, $priority + 2, 'report');

            if ($def !== null) {
                $def['description'] = '按月看《'.$formName.'》的条数'.($money !== null ? '和「'.ReportDraft::clean((string) $money['label']).'」合计' : '').'（按表单字段自动推断）。';
                $out[$prefix.$hash.'_trend'] = $def;
            }
        }

        return $out;
    }

    /**
     * 整套系统推断，流程单据（业务单据）排前面，每张单据先出主报表，再轮到预警和趋势，最多 $limit 张。
     *
     * @param  list<string>  $skipForms  已经有行业版式的表单 key（专家模式补空白模块时跳过）
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(Blueprint $blueprint, int $limit, array $skipForms = [], int $priorityBase = 500, string $prefix = 'generic_'): array
    {
        $columns = array_values(array_filter($blueprint->formColumns(), static fn (array $c): bool => ! in_array((string) ($c['key'] ?? ''), $skipForms, true)));
        usort($columns, static fn (array $a, array $b): int => ((($b['node_type'] ?? '') === 'flow_form') <=> (($a['node_type'] ?? '') === 'flow_form')));

        $byForm = [];

        foreach ($columns as $i => $column) {
            $flows = self::forForm($blueprint, $column, $priorityBase + $i * 3, $prefix);

            if ($flows !== []) {
                $byForm[] = $flows;
            }
        }

        // 轮流取：每张单据的主报表先上，再轮第二张、第三张，免得前几张单据把名额占光
        $out = [];

        for ($round = 0; $round < 3 && count($out) < $limit; $round++) {
            foreach ($byForm as $flows) {
                $codes = array_keys($flows);

                if (isset($codes[$round]) && count($out) < $limit) {
                    $out[$codes[$round]] = $flows[$codes[$round]];
                }
            }
        }

        return $out;
    }

    /**
     * 专家模式：行业版式没覆盖到的模块（一级分组）各补一张主报表，最多 $limit 张。
     *
     * @param  list<array<string, mixed>>  $packFlows  知识包 data_flows
     * @return array<string, array<string, mixed>>
     */
    public static function supplement(Blueprint $blueprint, array $packFlows, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $covered = [];
        $names = [];

        foreach ($packFlows as $flow) {
            $covered[(string) ($flow['source']['form_key'] ?? '')] = true;
            $names[(string) ($flow['source']['form_name'] ?? '')] = true;
        }

        $parents = [];
        $coveredGroups = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $group = (string) ($column['parent_key'] ?? '');
            $isCovered = isset($covered[$key]) || isset($names[(string) ($column['name'] ?? '')]);

            if ($isCovered) {
                $coveredGroups[$group] = true;
            }

            $parents[$group][] = $column;
        }

        $out = [];
        $i = 0;

        foreach ($parents as $group => $columns) {
            if (isset($coveredGroups[$group]) || count($out) >= $limit) {
                continue;
            }

            usort($columns, static fn (array $a, array $b): int => ((($b['node_type'] ?? '') === 'flow_form') <=> (($a['node_type'] ?? '') === 'flow_form')));

            foreach ($columns as $column) {
                $flows = self::forForm($blueprint, $column, 450 + $i++, 'infer_');
                $main = array_key_first($flows);

                if ($main !== null && ! str_ends_with((string) $main, '_due') && ! str_ends_with((string) $main, '_trend')) {
                    $out[(string) $main] = $flows[$main];
                    break;
                }
            }
        }

        return $out;
    }

    // ---------- 内部 ----------

    /** @return list<array<string, mixed>> 最多两项：等级 / 类型类下拉 + 部门 */
    private static function dimensions(array $top): array
    {
        $select = static fn (array $f): bool => in_array((string) $f['type'], ['select', 'radio'], true) && count(self::options($f)) >= 2 && preg_match('/^是否|状态/u', (string) $f['label']) !== 1;
        $level = self::first($top, static fn (array $f): bool => $select($f) && preg_match(self::LEVEL, (string) $f['label']) === 1);
        $type = self::first($top, static fn (array $f): bool => $select($f) && preg_match(self::TYPE, (string) $f['label']) === 1);
        $dept = self::first($top, static fn (array $f): bool => in_array((string) $f['type'], ['department_picker', 'department_multi'], true));
        $any = self::first($top, $select);
        $status = self::first($top, static fn (array $f): bool => in_array((string) $f['type'], ['select', 'radio'], true) && preg_match('/状态/u', (string) $f['label']) === 1);

        $first = $level ?? $type ?? $any ?? $status;
        $dims = array_values(array_filter([$first, $dept]));

        if ($dims === [] && $status !== null) {
            $dims = [$status];
        }

        $seen = [];

        return array_values(array_filter($dims, static function (array $f) use (&$seen): bool {
            if (isset($seen[$f['code']])) {
                return false;
            }

            return $seen[$f['code']] = true;
        }));
    }

    /** @return list<array<string, mixed>> */
    private static function measures(array $top): array
    {
        $out = [];
        $numbers = array_values(array_filter($top, static fn (array $f): bool => (string) $f['type'] === 'number'));

        foreach ($numbers as $f) {
            $label = (string) $f['label'];

            if (preg_match(self::MONEY, $label) === 1 && count(array_filter($out, static fn (array $m): bool => $m['func'] === 'sum')) < 2) {
                $out[] = ['func' => 'sum', 'field' => (string) $f['code']];
            } elseif ((preg_match(self::DURATION, $label) === 1 || preg_match(self::SCORE, $label) === 1) && count(array_filter($out, static fn (array $m): bool => $m['func'] === 'avg')) < 2) {
                $out[] = ['func' => 'avg', 'field' => (string) $f['code']];
            } elseif (preg_match('/伤亡|人数|数量/u', $label) === 1 && count($out) < 4) {
                $out[] = ['func' => 'sum', 'field' => (string) $f['code']];
            }
        }

        // 从开始到办完用了几天：发现 / 发生 / 报修 → 完成 / 验收 / 完工
        $from = self::first($top, static fn (array $f): bool => self::isDate($f) && preg_match('/发现|发生|报修|申请|下单|登记|提出/u', (string) $f['label']) === 1);
        $to = self::first($top, static fn (array $f): bool => self::isDate($f) && preg_match('/完成|完工|办结|闭环|验收|关闭/u', (string) $f['label']) === 1);

        if ($from !== null && $to !== null && $from['code'] !== $to['code']) {
            $out[] = ['func' => 'avg', 'between' => [(string) $from['code'], (string) $to['code']]];
        }

        // 超期率、闭环率：状态类选项里真有这些值才算
        foreach ($top as $f) {
            if (! in_array((string) $f['type'], ['select', 'radio'], true) || preg_match('/状态|结果|结论/u', (string) $f['label']) !== 1) {
                continue;
            }

            $options = self::options($f);
            $overdue = array_values(array_filter($options, static fn (string $o): bool => self::hasAny($o, self::OVERDUE) && preg_match('/^(未|不|非|没)/u', $o) !== 1));
            $closed = array_values(array_filter($options, static fn (string $o): bool => in_array($o, self::CLOSED, true)));

            if ($closed !== []) {
                $out[] = ['func' => 'ratio', 'field' => (string) $f['code'], 'values' => $closed, 'as' => preg_match('/闭环/u', implode('', $closed)) === 1 ? '闭环率' : '完成率'];
            }

            if ($overdue !== []) {
                $out[] = ['func' => 'ratio', 'field' => (string) $f['code'], 'values' => $overdue, 'as' => '超期率'];
            }

            if ($closed !== [] || $overdue !== []) {
                break;
            }
        }

        return array_slice($out, 0, 6);
    }

    private static function compile(string $code, string $name, string $formKey, string $formName, array $spec, array $fields, int $priority, string $kind): ?array
    {
        $compiled = ReportSpec::compile($code, $name, $formKey, $formName, $spec, $fields);
        $def = $compiled['definition'];
        $def['priority'] = $priority;
        $def['kind'] = $kind;
        $def['schedule'] = 'daily_1';
        $def['inferred'] = true;
        $data = self::preview($def, $fields, $formKey, $formName);

        if ($data['nodes'] === [] || ! DataFlowBuilder::validate($data, $name)->passed()) {
            return null;
        }

        return $def;
    }

    private static function preview(array $def, array $fields, string $formKey, string $formName): array
    {
        return (new DataFlowBuilder)->build($def, [], $fields, $formKey, $formName)['data'];
    }

    private static function first(array $fields, callable $test): ?array
    {
        foreach ($fields as $f) {
            if ($test($f)) {
                return $f;
            }
        }

        return null;
    }

    private static function isDate(array $f): bool
    {
        return in_array((string) ($f['type'] ?? ''), ['date_time', 'date', 'datetime'], true);
    }

    /** @return list<string> */
    private static function options(array $f): array
    {
        $raw = $f['specialSettings']['options'] ?? $f['options'] ?? [];

        return array_values(array_filter(array_map(static fn ($o): string => trim((string) (is_array($o) ? ($o['label'] ?? '') : $o)), is_array($raw) ? $raw : [])));
    }

    private static function hasAny(string $text, array $words): bool
    {
        foreach ($words as $w) {
            if (mb_strpos($text, $w) !== false) {
                return true;
            }
        }

        return false;
    }

    /** 「隐患登记台账」→「隐患」，「安全培训记录」→「安全培训」 */
    public static function stem(string $formName): string
    {
        $stem = (string) preg_replace('/(登记台账|台账|登记表|登记|记录表|记录|档案|清单|报告|申请单|申请表|申请|管理表|管理)$/u', '', $formName);

        return mb_strlen($stem) >= 2 ? mb_substr($stem, 0, 10) : mb_substr($formName, 0, 10);
    }
}

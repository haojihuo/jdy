<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 同步到平台之前，在本地把平台保存规则时会查的再查一遍（docgen-service RuleValidator 的同一套口径）。
 *
 * 平台没有「只校验不写」的接口：本地查不出来的，只能等平台拒了再整趟退回。所以这里宁可多查：
 * 预检（SyncPrecheck）、首次发布（BlueprintImporter）都先过这一关，查出问题就不去写平台。
 */
final class DocRuleCheck
{
    /**
     * @param  array<string, mixed>  $rule
     * @return list<string> 问题（空 = 平台会收）
     */
    public static function problems(Blueprint $bp, array $rule): array
    {
        // 和写进平台的那一份比（DocRulePayload 会先去掉审批人和靠他推的项）
        $rule = DocRules::dropApproverMappings($bp, DocRules::normalize($bp, $rule))[0];
        $name = $rule['name'];
        $src = (string) $rule['source'];
        $dst = (string) $rule['target'];
        $out = [];

        if (! $bp->isFormColumn($src) || ! $bp->isFormColumn($dst) || $src === $dst) {
            return ["「{$name}」：来源单据和目标单据要是两张不同的单据"];
        }
        $srcFields = $bp->fields($src);
        $dstFields = $bp->fields($dst);
        if ($srcFields === [] || $dstFields === []) {
            return ["「{$name}」：单据还没有填写项，等字段生成后再同步"];
        }
        $srcAll = DocRuleFields::byId($srcFields);
        $srcRoot = DocRuleFields::byId(DocRuleFields::root($srcFields));
        $dstAll = DocRuleFields::byId($dstFields);
        $dstRoot = DocRuleFields::byId(DocRuleFields::root($dstFields));

        if ($rule['trigger'] !== 'manual' && ! DocRules::isFlow($bp, $src)) {
            $out[] = "「{$name}」：自动生成要在审批流程结束时触发，".DocRules::formName($bp, $src).'不走审批，只能手工生成';
        }
        if ($rule['split'] === 'row' && ($srcAll[(string) $rule['row_subform']]['type'] ?? '') !== 'subform') {
            $out[] = "「{$name}」：按明细一行一张，要选来源单据里的一张明细";
        }
        if ($rule['mappings'] === []) {
            $out[] = "「{$name}」：至少要带过去一项";
        }

        $rowCols = $rule['split'] === 'row' ? DocRuleFields::byId(DocRuleFields::columnsOf($srcFields, (string) $rule['row_subform'])) : [];
        $covered = [];
        foreach ($rule['mappings'] as $m) {
            $to = $dstRoot[(string) $m['target']] ?? null;
            $kind = (string) ($m['source']['kind'] ?? '');
            if ($to === null || ! DocRuleFields::writable($to)) {
                $out[] = "「{$name}」：有一项要填的不在".DocRules::formName($bp, $dst).'的主表里，或者不能由程序填（如流水号）';

                continue;
            }
            $covered[(string) $to['id']] = true;
            $label = (string) ($to['label'] ?? '');
            if ($kind === 'root' || $kind === 'row') {
                $from = ($kind === 'row' ? $rowCols : $srcRoot)[(string) ($m['source']['field'] ?? '')] ?? null;
                if ($from === null) {
                    $out[] = "「{$name}」：「{$label}」的来源不在".DocRules::formName($bp, $src).'里';
                } elseif (! DocRuleFields::compatible((string) $from['type'], (string) $to['type'])) {
                    $out[] = "「{$name}」：「{$from['label']}」和「{$label}」的类型对不上";
                }
            } elseif ($kind === 'const') {
                $value = trim((string) ($m['source']['value'] ?? ''));
                $options = DocRuleFields::options($to);
                if (! in_array((string) $to['type'], DocRuleFields::CONST_TARGETS, true) || $value === '' || mb_strlen($value) > 500) {
                    $out[] = "「{$name}」：「{$label}」填不了固定值「{$value}」";
                } elseif (in_array((string) $to['type'], DocRuleFields::NUMERIC, true) && ! is_numeric($value)) {
                    $out[] = "「{$name}」：「{$label}」是数字，固定值要填数字";
                } elseif (in_array((string) $to['type'], DocRuleFields::CHOICE, true) && $options !== [] && ! in_array($value, $options, true)) {
                    $out[] = "「{$name}」：「{$label}」没有「{$value}」这个选项";
                }
            } elseif ($kind === 'member_dept') {
                $of = $dstRoot[(string) ($m['source']['of'] ?? '')] ?? null;
                if (! in_array((string) ($to['type'] ?? ''), ['department_picker', 'department_multi'], true) || $of === null
                    || ! in_array((string) ($of['type'] ?? ''), DocRuleFields::MEMBER, true) || (string) $of['id'] === (string) $to['id']) {
                    $out[] = "「{$name}」：「{$label}」填人员的部门，要在".DocRules::formName($bp, $dst).'的主表里选一个人员项';
                }
            } elseif ($kind === 'now') {
                if (($to['type'] ?? '') !== 'date_time') {
                    $out[] = "「{$name}」：「{$label}」不是日期，不能填生成时的时间";
                }
            } else {
                $out[] = "「{$name}」：「{$label}」没有选从哪来";
            }
        }

        $missing = [];
        foreach ($dstRoot as $id => $f) {
            if (($f['required'] ?? false) === true && DocRuleFields::writable($f) && ! isset($covered[$id])) {
                $missing[] = (string) ($f['label'] ?? $id);
            }
        }
        // 生成草稿时主表必填项可以空着（docgen 草稿放宽，提交时页面查必填）
        if ($missing !== [] && $rule['submit_mode'] !== 'draft') {
            $out[] = "「{$name}」：".DocRules::formName($bp, $dst).'的必填项直接提交时没有来源：'.implode('、', $missing).'（平台要求必填项都要有来源；说明从哪一项带过去、填什么，或者客户说这几项可以先空着）';
        }

        foreach ($rule['subforms'] as $s) {
            $filled = array_flip(array_column($s['columns'] ?? [], 'target'));
            if (($dstAll[(string) $s['target']]['type'] ?? '') !== 'subform' || ($srcAll[(string) $s['source']]['type'] ?? '') !== 'subform' || $filled === []) {
                $out[] = "「{$name}」：整张明细带过去要在两边各选一张明细，至少配一列";

                continue;
            }
            foreach (DocRuleFields::columnsOf($dstFields, (string) $s['target']) as $c) {
                if (($c['required'] ?? false) === true && DocRuleFields::writable($c) && ! isset($filled[(string) $c['id']])) {
                    $out[] = "「{$name}」：明细「".($dstAll[(string) $s['target']]['label'] ?? '').'」的必填列「'.($c['label'] ?? '').'」没有来源';
                }
            }
        }

        if (count($rule['conditions']) > 10) {
            $out[] = "「{$name}」：生成条件太多（最多 10 个）";
        }
        // 复测 F6 · S2：同一项等于两个值、范围上下颠倒……这种条件永远不会满足，不能当配好了
        $conflict = DocRuleConditions::conflict($rule['conditions'], $srcRoot);
        if ($conflict !== null) {
            $out[] = "「{$name}」：生成条件{$conflict}";
        }
        foreach ($rule['conditions'] as $c) {
            $f = $srcRoot[(string) $c['field']] ?? null;
            $problem = $f === null ? '生成条件用到的项不在来源单据的主表里' : self::conditionProblem($f, (string) $c['op'], (string) $c['value']);
            if ($problem !== null) {
                $out[] = "「{$name}」：{$problem}";
            }
        }

        if (count($rule['writebacks']) > 5) {
            $out[] = "「{$name}」：回写太多（最多 5 条）";
        }
        foreach ($rule['writebacks'] as $w) {
            if ($w['on'] !== 'generated' && ! DocRules::isFlow($bp, $dst)) {
                $out[] = "「{$name}」：".DocRules::formName($bp, $dst).'不走审批，回写只能在它生成出来时写';
            }
            foreach ($w['sets'] as $s) {
                $f = $srcRoot[(string) $s['field']] ?? null;
                $problem = $f === null ? '回写的项不在来源单据的主表里' : self::writebackProblem($f, is_array($s['value'] ?? null) ? $s['value'] : [], $dstRoot);
                if ($problem !== null) {
                    $out[] = "「{$name}」：{$problem}";
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 所有规则的问题，外加「几条规则绕成一圈停不下来」（平台启用时会拒）。
     *
     * @return array<string, list<string>> key => 问题
     */
    public static function all(Blueprint $bp): array
    {
        $out = [];
        foreach (DocRules::all($bp) as $rule) {
            $problems = self::problems($bp, $rule);
            if ($problems !== []) {
                $out[(string) ($rule['key'] ?? '')] = $problems;
            }
        }
        foreach (self::cycles($bp) as $key) {
            $out[$key][] = '几条自动生成绕成了一圈（甲生成乙、乙又生成甲），停不下来：给其中一条加上生成条件，或者改成审批被退回时生成';
        }

        return $out;
    }

    /** 无条件的规则里，哪几条在圈上 @return list<string> */
    public static function cycles(Blueprint $bp): array
    {
        $edges = [];
        $keys = [];
        // 只算能写进平台的（还没配上的不会去平台，绕不成圈）
        foreach (DocRules::ready($bp) as $rule) {
            // 平台的口径（RuleConfig::guarded）：配了生成条件，或只在被退回时生成；手工生成的规则也算在圈里
            $guarded = ($rule['conditions'] ?? []) !== [] || ($rule['trigger'] ?? '') === 'rejected';
            if (! $guarded) {
                $edges[(string) $rule['source']][] = (string) $rule['target'];
                $keys[(string) $rule['source'].'|'.(string) $rule['target']] = (string) ($rule['key'] ?? '');
            }
        }
        $out = [];
        foreach ($keys as $pair => $key) {
            [$from, $to] = explode('|', $pair, 2);
            $stack = [$to];
            $seen = [];
            while ($stack !== []) {
                $node = array_pop($stack);
                if ($node === $from) {
                    $out[] = $key;
                    break;
                }
                if (isset($seen[$node])) {
                    continue;
                }
                $seen[$node] = true;
                foreach ($edges[$node] ?? [] as $next) {
                    $stack[] = $next;
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $f */
    public static function conditionProblem(array $f, string $op, string $value): ?string
    {
        $label = '「'.($f['label'] ?? '').'」';
        $type = (string) ($f['type'] ?? '');
        if (! in_array($op, DocRuleFields::OPS, true)) {
            return $label.'没有说怎么比';
        }
        if (in_array($op, ['empty', 'not_empty'], true)) {
            return null;
        }
        if (in_array($op, DocRuleFields::ORDERED_OPS, true) && ! in_array($type, DocRuleFields::NUMERIC, true)) {
            return $label.'不是数字，不能比大小';
        }
        if (! in_array($type, DocRuleFields::COMPARABLE, true)) {
            return $label.'这种项只能判断「填了 / 没填」';
        }
        if (trim($value) === '' || mb_strlen($value) > 200) {
            return $label.'要说和什么比';
        }
        if (in_array($type, DocRuleFields::NUMERIC, true) && ! is_numeric($value)) {
            return $label.'是数字，比较的值要是数字';
        }
        $options = DocRuleFields::options($f);
        if (in_array($type, DocRuleFields::CHOICE, true) && $options !== [] && ! in_array($value, $options, true)) {
            return $label.'没有「'.mb_substr($value, 0, 20).'」这个选项（可选：'.implode('、', $options).'）';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $f  被回写的来源项
     * @param  array<string, mixed>  $value
     * @param  array<string, array<string, mixed>>  $dstRoot
     */
    public static function writebackProblem(array $f, array $value, array $dstRoot): ?string
    {
        $label = '「'.($f['label'] ?? '').'」';
        if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::WRITEBACK_TYPES, true)) {
            return $label.'这种项不能回写（只能写文字、数字、下拉、单选、日期）';
        }
        if (($f['readonly'] ?? false) !== true) {
            return $label.'不是只读项：平台只回写只读项（免得人改的和程序写的打架）';
        }
        if (DocRuleFields::formula($f)) {
            return $label.'是自动算的，不能回写';
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', (string) ($f['code'] ?? '')) !== 1) {
            return $label.'的存储标识不能回写';
        }
        $type = (string) $f['type'];

        return match ((string) ($value['kind'] ?? '')) {
            'const' => $type === 'date_time' ? $label.'是日期，不能填固定值'
                : (trim((string) ($value['value'] ?? '')) === '' ? $label.'要写成什么没说'
                : (in_array($type, DocRuleFields::CHOICE, true) && DocRuleFields::options($f) !== [] && ! in_array((string) $value['value'], DocRuleFields::options($f), true)
                    ? $label.'没有「'.$value['value'].'」这个选项' : null)),
            'now' => $type === 'date_time' ? null : $label.'不是日期，不能填时间',
            'target' => isset($dstRoot[(string) ($value['field'] ?? '')]) && DocRuleFields::compatible((string) $dstRoot[(string) $value['field']]['type'], $type)
                ? null : $label.'要取的目标单据项不在或类型对不上',
            default => $label.'要写成什么没说',
        };
    }
}

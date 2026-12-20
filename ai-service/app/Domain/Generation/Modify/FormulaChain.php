<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 复测 F12（HK12 阻塞①）：公式依赖链核对。
 *
 * 会话 81：「有差异项数改成自动算」，模型在明细里加了只读的「差异计数」却没给公式，主表 = SUM([盘点明细-差异计数])——
 * 有差异项数永远是 0，生成规则「有差异项数 > 0」永远不触发；回复却说改好了。以前只看「这一项有没有公式」，
 * 不往下看公式引用的项自己有没有值。
 *
 * 现在沿公式往下查（最多 4 层），落到「没有值来源」的项就算断了：
 *  - 只读又没公式的（谁都填不了）；
 *  - 这次新加、没公式、也不必填的（模型自己加的辅助列）；
 *  - 要的是计数（…项数 / 条数 / 行数），落到了不必填、没默认值的手填项。
 * 普通的合计（SUM 明细里人填的金额）不算断——那是正常的手填来源，不冤枉。
 * 纯规则、不调模型。
 */
final class FormulaChain
{
    /** 计数类的名字 */
    public const COUNT_LABEL = '/(?:项数|条数|个数|行数|次数|处数|件数)(?:（[^）]*）)?$/u';

    private const SYSTEM_TYPES = ['creator', 'created_at', 'updated_at', 'serial_number', 'auto_number', 'flow_status'];

    /** 这一项的公式（默认值公式 / 计算公式），没有返回空串 */
    public static function formulaOf(array $f): string
    {
        $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        if (($ss['defaultMode'] ?? '') === 'formula' && trim((string) ($ss['defaultFormulaText'] ?? '')) !== '') {
            return trim((string) $ss['defaultFormulaText']);
        }
        if (trim((string) ($ss['formulaText'] ?? '')) !== '') {
            return trim((string) $ss['formulaText']);
        }

        return trim((string) ($f['formula'] ?? ''));
    }

    /**
     * 公式往下引用到的、没有值来源的项（名字）。这一项自己没公式返回空（由调用方自己判）。
     *
     * @param  array<string, true>  $written  别的规则 / 回写会写进来的项 id
     * @param  array<string, true>  $fresh  这次新加的项 id
     * @return list<string>
     */
    public static function deadLeaves(Blueprint $bp, string $formKey, string $fieldId, array $written = [], array $fresh = []): array
    {
        $fields = $bp->fields($formKey);
        $byId = [];
        foreach ($fields as $f) {
            if (isset($f['id'])) {
                $byId[(string) $f['id']] = $f;
            }
        }
        $start = $byId[$fieldId] ?? null;
        if ($start === null || self::formulaOf($start) === '') {
            return [];
        }
        $strict = preg_match(self::COUNT_LABEL, (string) ($start['label'] ?? '')) === 1;
        $out = [];
        $seen = [$fieldId => true];
        $queue = [[$start, 0]];
        while ($queue !== []) {
            [$f, $depth] = array_shift($queue);
            foreach (self::refs(self::formulaOf($f), $fields, $byId) as $ref) {
                $id = (string) ($ref['id'] ?? '');
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                if (self::formulaOf($ref) !== '') {
                    if ($depth < 4) {
                        $queue[] = [$ref, $depth + 1];
                    }

                    continue;
                }
                if (self::dead($ref, $written, $fresh, $strict)) {
                    $out[] = (string) ($ref['label'] ?? $id);
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** 没公式的这一项有没有值来源 */
    public static function dead(array $f, array $written = [], array $fresh = [], bool $strict = false): bool
    {
        if (in_array((string) ($f['type'] ?? ''), self::SYSTEM_TYPES, true) || isset($written[(string) ($f['id'] ?? '')])) {
            return false;
        }
        $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        $default = ! in_array($ss['defaultValue'] ?? '', ['', null, []], true) || ($ss['defaultCurrentTime'] ?? false) === true;
        $required = ($f['required'] ?? false) === true;
        if (($f['readonly'] ?? false) === true && ! $default) {
            return true;
        }
        if ($required || $default) {
            return false;
        }

        // 计数链落到人选的判定项（下拉 / 单选）是正常来源；只有不必填的数字项（该算没算的标记列）才算断
        return in_array((string) ($f['type'] ?? ''), ['number', 'money', 'formula'], true) && ($strict || isset($fresh[(string) ($f['id'] ?? '')]));
    }

    /**
     * 公式里引用的项：[名字]、[明细名-列名]、[id]、[code]。
     *
     * @return list<array<string, mixed>>
     */
    public static function refs(string $formula, array $fields, array $byId): array
    {
        if (preg_match_all('/\[([^\[\]]+)\]/u', $formula, $m) < 1) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $token) {
            $token = trim((string) $token);
            $hit = $byId[$token] ?? null;
            if ($hit === null) {
                foreach ($fields as $f) {
                    $label = (string) ($f['label'] ?? '');
                    $parent = $byId[(string) ($f['parentId'] ?? '')] ?? null;
                    $full = $parent !== null ? (string) ($parent['label'] ?? '').'-'.$label : $label;
                    if ($token === $full || $token === (string) ($f['code'] ?? '') || ($parent === null && $token === $label)) {
                        $hit = $f;
                        break;
                    }
                }
            }
            if ($hit === null) {
                // 「明细名-列名」对不上全名时按列名找（只在明细列里找，唯一才算）
                $tail = str_contains($token, '-') ? mb_substr($token, mb_strrpos($token, '-') + 1) : '';
                $cands = $tail === '' ? [] : array_values(array_filter($fields, static fn (array $f): bool => (string) ($f['label'] ?? '') === $tail && ($f['parentId'] ?? null) !== null));
                $hit = count($cands) === 1 ? $cands[0] : null;
            }
            if ($hit !== null) {
                $out[] = $hit;
            }
        }

        return $out;
    }

    /** 这次新加的项 id（按表单） @return array<string, true> */
    public static function fresh(Blueprint $before, Blueprint $after, string $formKey): array
    {
        $old = [];
        foreach ($before->fields($formKey) as $f) {
            $old[(string) ($f['id'] ?? '')] = true;
        }
        $out = [];
        foreach ($after->fields($formKey) as $f) {
            $id = (string) ($f['id'] ?? '');
            if ($id !== '' && ! isset($old[$id])) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /**
     * 生成侧兜底（修改路径）：主表「<取值>项数」= SUM([明细-X])，X 是没公式的数字列、明细里另有一列的选项正好是那个取值
     * （「有差异项数」↔ 差异判定的「有差异」）：给 X 补上 IF([明细-那一列]="取值",1,0)。
     * 名字里的取值对不上、或者有好几列都对得上的，不补（交给核对如实说）。
     *
     * @return array{blueprint: Blueprint, fixed: list<string>}
     */
    public static function fillCountFlags(Blueprint $bp, ?Blueprint $before = null): array
    {
        $fixed = [];
        foreach ($bp->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $bp->fields($key);
            // 只补这一轮动过的：辅助列是新加的，或者主表那一项的公式这次变了（老系统里别处的问题不顺手改）
            $old = [];
            foreach ($before !== null ? $before->fields($key) : [] as $f) {
                $old[(string) ($f['id'] ?? '')] = $f;
            }
            $byId = [];
            foreach ($fields as $f) {
                if (isset($f['id'])) {
                    $byId[(string) $f['id']] = $f;
                }
            }
            $changed = false;
            foreach ($fields as $f) {
                $label = (string) ($f['label'] ?? '');
                if (($f['parentId'] ?? null) !== null || preg_match(self::COUNT_LABEL, $label) !== 1) {
                    continue;
                }
                if (preg_match('/^\s*SUM\s*\(\s*\[([^\[\]]+)\]\s*\)\s*$/iu', self::formulaOf($f), $m) !== 1) {
                    continue;
                }
                $refs = self::refs('['.$m[1].']', $fields, $byId);
                $flag = $refs[0] ?? null;
                if ($flag === null || self::formulaOf($flag) !== '' || ($flag['type'] ?? '') !== 'number' || ($flag['parentId'] ?? null) === null) {
                    continue;
                }
                if ($before !== null && isset($old[(string) ($flag['id'] ?? '')]) && self::formulaOf($old[(string) ($f['id'] ?? '')] ?? []) === self::formulaOf($f)) {
                    continue;
                }
                $parent = $byId[(string) $flag['parentId']] ?? null;
                $cands = [];
                foreach ($fields as $c) {
                    if (($c['parentId'] ?? null) !== $flag['parentId'] || ! in_array((string) ($c['type'] ?? ''), ['select', 'radio'], true)) {
                        continue;
                    }
                    $opts = is_array($c['specialSettings']['options'] ?? null) ? $c['specialSettings']['options'] : (is_array($c['options'] ?? null) ? $c['options'] : []);
                    foreach ($opts as $o) {
                        $text = trim(is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o);
                        if (mb_strlen($text) >= 2 && str_starts_with($label, $text)) {
                            $cands[] = [$text, $c];
                        }
                    }
                }
                usort($cands, static fn (array $a, array $b): int => mb_strlen($b[0]) <=> mb_strlen($a[0]));
                $value = $cands[0][0] ?? null;
                $column = $cands[0][1] ?? null;
                // 一样长的取值落在两列上：认不准是哪一列，不补
                if (isset($cands[1]) && mb_strlen($cands[1][0]) === mb_strlen((string) $value) && ($cands[1][1]['id'] ?? null) !== ($column['id'] ?? null)) {
                    $column = null;
                }
                $formula = null;
                $what = '';
                if (is_array($column) && $value !== null && $parent !== null) {
                    $formula = sprintf('IF([%s-%s]="%s",1,0)', (string) $parent['label'], (string) $column['label'], str_replace('"', '', $value));
                    $what = '「'.(string) ($column['label'] ?? '').'」是「'.$value.'」的行';
                } elseif ($cands === [] && $parent !== null && preg_match('/^(.{2,4}?)(?:的)?(?:行数|项数|条数|个数|处数)$/u', $label, $q) === 1 && $q[1] !== '明细') {
                    // 复测 F12（HK12 实测）：「差异行数只数差异数量不是 0 的行」——取值不是选项，是同一明细里以「差异」开头的那一列数字不为 0
                    $nums = array_values(array_filter($fields, static fn (array $c): bool => ($c['parentId'] ?? null) === $flag['parentId'] && ($c['id'] ?? null) !== $flag['id']
                        && in_array((string) ($c['type'] ?? ''), ['number', 'money'], true) && str_starts_with((string) ($c['label'] ?? ''), $q[1])));
                    // 已经是 0/1 计数列的不算；还剩几列时取「…数量」那一列（差异数量 / 差异金额 → 差异数量）
                    $nums = array_values(array_filter($nums, static fn (array $c): bool => preg_match('/^\s*IF\s*\(.*,\s*[01]\s*,\s*[01]\s*\)\s*$/su', self::formulaOf($c)) !== 1));
                    if (count($nums) > 1) {
                        $nums = array_values(array_filter($nums, static fn (array $c): bool => preg_match('/数量$/u', (string) ($c['label'] ?? '')) === 1));
                    }
                    if (count($nums) === 1) {
                        $formula = sprintf('IF([%s-%s]=0,0,1)', (string) $parent['label'], (string) $nums[0]['label']);
                        $what = '「'.(string) $nums[0]['label'].'」不为 0 的行';
                    }
                }
                if ($formula === null) {
                    continue;
                }
                foreach ($fields as $i => $c) {
                    if (($c['id'] ?? null) === $flag['id']) {
                        $ss = is_array($c['specialSettings'] ?? null) ? $c['specialSettings'] : [];
                        $ss['defaultMode'] = 'formula';
                        $ss['defaultFormulaText'] = $formula;
                        $ss['formulaMode'] = $ss['formulaMode'] ?? 'auto';
                        $fields[$i]['specialSettings'] = $ss;
                        $fields[$i]['readonly'] = true;
                        $fixed[] = $what.'，「'.(string) $flag['label'].'」自动记 1，否则记 0（「'.$label.'」就是它们的合计）';
                        $changed = true;
                    }
                }
            }
            if ($changed) {
                $form = $bp->form($key) ?? [];
                $form['fieldSchema'] = $fields;
                $forms = $bp->forms();
                $forms[$key] = $form;
                $bp = $bp->with('forms', $forms);
            }
        }

        return ['blueprint' => $bp, 'fixed' => $fixed];
    }

    /**
     * [fld_17] / [book_qty] / [stocktake_lines-book_qty] / [盘点明细.账面数量] → [盘点明细-账面数量]（明细里的列）或 [名字]（主表项）。
     * 认不出的原样留着，交给后面的校验驳回。
     *
     * @param  list<array<string, mixed>>  $fields
     */
    private static function labelRefs(string $formula, array $fields): string
    {
        $find = static function (string $ref, ?string $parentId = null, bool $anyParent = false) use ($fields): ?array {
            $ref = trim($ref);
            foreach ($fields as $f) {
                if (! $anyParent && (string) ($f['parentId'] ?? '') !== (string) ($parentId ?? '')) {
                    continue;
                }
                if (in_array($ref, [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), trim((string) ($f['label'] ?? ''))], true)) {
                    return $f;
                }
            }

            return null;
        };
        $labelOf = static function (string $id) use ($fields): string {
            foreach ($fields as $f) {
                if ((string) ($f['id'] ?? '') === $id) {
                    return trim((string) ($f['label'] ?? ''));
                }
            }

            return '';
        };

        return (string) preg_replace_callback('/\[([^\[\]]+)\]/u', static function (array $r) use ($find, $labelOf): string {
            $ref = trim($r[1]);
            $parts = preg_split('/\s*[-.．]\s*/u', $ref, 2) ?: [$ref];
            if (count($parts) === 2) {
                $sub = $find($parts[0]);
                if ($sub !== null && ($sub['type'] ?? '') === 'subform') {
                    $col = $find($parts[1], (string) ($sub['id'] ?? ''));
                    if ($col !== null) {
                        return '['.trim((string) $sub['label']).'-'.trim((string) $col['label']).']';
                    }
                }
                if ($find($ref, null, true) === null) {
                    return $r[0];
                }
            }
            $f = $find($ref, null, true);
            if ($f === null) {
                return $r[0];
            }
            $parent = (string) ($f['parentId'] ?? '');

            return $parent !== '' && $labelOf($parent) !== ''
                ? '['.$labelOf($parent).'-'.trim((string) $f['label']).']'
                : '['.trim((string) $f['label']).']';
        }, $formula);
    }

    /**
     * 复测 F12（HK12 实测）：「差异行数只数差异数量不是 0 的行」，模型写 SUM(IF([盘点明细-差异数量]<>0,1,0))——
     * 平台的合计函数括号里不能再套括号，整条被拒，一处都没改。按平台能算的写法拆开：
     * 明细里加一列「计入X」= IF(条件,1,0)（每行自己算），主表 X = SUM([明细-计入X])。
     * 条件里只引用同一个明细的列时才拆；拆不了的原样交给校验（照旧拒、照旧说清楚）。
     *
     * @param  list<array<string, mixed>>  $ops
     * @return array{ops: list<array<string, mixed>>, notes: list<string>}
     */
    public static function splitSumIf(Blueprint $bp, array $ops): array
    {
        $out = [];
        $notes = [];
        // 复测 F13（HK13 一般 7）：同一批里先 add_field「过期报损项数」、再 set_formula 指向它的新 key——蓝本里还没有这一项，
        // 以前认不出名字、不拆，整条被拒两轮。本批新加的项按 key / 名字也认
        $added = [];
        foreach ($ops as $op) {
            if (($op['op'] ?? '') === 'add_field' && is_array($op['field'] ?? null)) {
                $l = (string) ($op['field']['label'] ?? '');
                foreach ([(string) ($op['field']['key'] ?? ''), (string) ($op['field']['code'] ?? ''), $l] as $k) {
                    if ($k !== '' && $l !== '') {
                        $added[(string) ($op['formKey'] ?? '')][$k] = $l;
                    }
                }
            }
        }
        foreach ($ops as $op) {
            $kind = (string) ($op['op'] ?? '');
            $formula = match ($kind) {
                'set_formula' => is_string($op['formula'] ?? null) ? trim($op['formula']) : '',
                'add_field' => is_string($op['field']['formula'] ?? null) ? trim($op['field']['formula']) : '',
                default => '',
            };
            $formKey = (string) ($op['formKey'] ?? '');
            $fields = $bp->fields($formKey);
            // COUNTIF([明细-列],"值") / COUNTIF([明细-列],">0")：平台没有 COUNTIF，等于 SUM(IF(条件,1,0))
            if ($formula !== '' && preg_match('/^COUNTIFS?\s*\(\s*(\[[^\[\]]+\])\s*,\s*(.+)\)$/iu', $formula, $cm) === 1) {
                $crit = trim($cm[2]);
                if (preg_match('/^"\s*(<>|!=|>=|<=|=|>|<)\s*(.*)"$/u', $crit, $q) === 1) {
                    $rhs = is_numeric(trim($q[2])) ? trim($q[2]) : '"'.trim($q[2]).'"';
                    $crit = ($q[1] === '!=' ? '<>' : $q[1]).$rhs;
                } else {
                    $crit = '='.$crit;
                }
                $formula = 'SUM(IF('.$cm[1].$crit.',1,0))';
            }
            // 复测 F13 自测：模型照提示里的「fld_17（code=book_qty）」写 [fld_17] / [stocktake_lines-book_qty] / [盘点明细.账面数量]，
            // 或者反着写 IF(条件,0,1)：先统一成 [明细名-列名]、IF(NOT(条件),1,0) 再拆
            if ($formula !== '' && preg_match('/^(?:SUM|COUNT)\s*\(\s*IF\s*\(/iu', $formula) === 1) {
                $formula = self::labelRefs($formula, $fields);
                if (preg_match('/^((?:SUM|COUNT)\s*\(\s*IF\s*\()(.+),\s*0\s*,\s*1\s*\)\s*\)$/iu', $formula, $inv) === 1) {
                    $formula = $inv[1].'NOT('.trim($inv[2]).'),1,0))';
                }
            }
            // 条件里直接写列名（[差异原因]）、而这一列只在一张明细里有：补上明细前缀
            if ($formula !== '' && preg_match('/^(?:SUM|COUNT)\s*\(\s*IF\s*\(/iu', $formula) === 1) {
                $formula = (string) preg_replace_callback('/\[([^\[\]-]+)\]/u', static function (array $r) use ($fields): string {
                    $hits = [];
                    foreach ($fields as $f) {
                        if (trim((string) ($f['label'] ?? '')) === trim($r[1]) && ($f['parentId'] ?? null) !== null) {
                            foreach ($fields as $p) {
                                if ((string) ($p['id'] ?? '') === (string) $f['parentId']) {
                                    $hits[] = (string) ($p['label'] ?? '');
                                }
                            }
                        }
                    }
                    $root = array_filter($fields, static fn (array $f): bool => trim((string) ($f['label'] ?? '')) === trim($r[1]) && ($f['parentId'] ?? null) === null);

                    return count($hits) === 1 && $root === [] ? '['.$hits[0].'-'.trim($r[1]).']' : $r[0];
                }, $formula);
            }
            if ($formula === '' || ($op['parentFieldId'] ?? '') !== '' || preg_match('/^(?:SUM|COUNT)\s*\(\s*IF\s*\((.+),\s*1\s*,\s*0\s*\)\s*\)$/iu', $formula, $m) !== 1) {
                $out[] = $op;

                continue;
            }
            $label = (string) ($op['field']['label'] ?? '');
            foreach ($fields as $f) {
                if ($kind === 'set_formula' && ($op['fieldId'] ?? '') !== '' && in_array((string) $op['fieldId'], [(string) ($f['id'] ?? ''), (string) ($f['code'] ?? ''), (string) ($f['label'] ?? '')], true)) {
                    $label = (string) ($f['label'] ?? '');
                }
            }
            if ($label === '' && $kind === 'set_formula') {
                $label = (string) ($added[$formKey][(string) ($op['fieldId'] ?? '')] ?? '');
            }
            $cond = trim($m[1]);
            preg_match_all('/\[([^\[\]-]+)-([^\[\]]+)\]/u', $cond, $refs, PREG_SET_ORDER);
            $subs = array_values(array_unique(array_map(static fn (array $r): string => trim($r[1]), $refs)));
            $sub = null;
            foreach ($fields as $f) {
                if (count($subs) === 1 && ($f['type'] ?? '') === 'subform' && trim((string) ($f['label'] ?? '')) === $subs[0]) {
                    $sub = $f;
                }
            }
            // 条件里还有不带明细前缀的引用（主表项）就不拆：明细行里算不到主表的值
            $bare = preg_replace('/\[[^\[\]-]+-[^\[\]]+\]/u', '', $cond);
            if ($sub === null || $label === '' || preg_match('/\[[^\[\]]+\]/u', (string) $bare) === 1) {
                $out[] = $op;

                continue;
            }
            $flag = mb_substr('计入'.$label, 0, 12);
            $exists = array_filter($fields, static fn (array $f): bool => (string) ($f['parentId'] ?? '') === (string) ($sub['id'] ?? '') && (string) ($f['label'] ?? '') === $flag);
            if ($exists === []) {
                $out[] = ['op' => 'add_field', 'formKey' => $formKey, 'parentFieldId' => (string) $sub['id'],
                    'field' => ['key' => 'cnt_'.substr(md5($flag), 0, 6), 'label' => $flag, 'type' => 'number']];
            }
            $out[] = ['op' => 'set_formula', 'formKey' => $formKey, 'fieldId' => $flag, 'formula' => 'IF('.$cond.',1,0)'];
            if ($kind === 'set_formula') {
                $op['formula'] = 'SUM(['.$subs[0].'-'.$flag.'])';
            } else {
                $op['field']['formula'] = 'SUM(['.$subs[0].'-'.$flag.'])';
            }
            $out[] = $op;
            $notes[] = '「'.$label.'」按条件数明细行，平台的合计里不能直接写条件：在「'.$subs[0].'」里加了一列「'.$flag.'」（符合条件记 1，否则记 0，自动算），「'.$label.'」= 这一列的合计。';
        }

        return ['ops' => $out, 'notes' => $notes];
    }
}

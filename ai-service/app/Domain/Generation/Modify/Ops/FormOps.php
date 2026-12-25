<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldMutator;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\FormulaNormalizer;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 表单上「要系统自己做」的三件事，对话里一句话就能落地（W3 · 表单聪明化）：
 *  - set_formula：「这个要能算出来」「合计」「时长」「超期天数」→ 给一项写上计算公式（没有这一项就新建一个数字项）；
 *  - set_serial_rule：「编号按 DH-年月日-001」→ 流水号规则（没有流水号就在最前面建一个「编号」）；
 *  - set_fill：「选了门店带出店长」→ 选择数据那一项的带出规则（本单没有「店长」就照来源的类型建一个只读项）。
 *
 * 以前这三样在对话里都做不到（CapabilityGaps 说「对话里设不了公式」），只能建系统时碰运气。
 * 实现全部复用生成阶段的同一套规则：公式走 FormulaNormalizer，新字段走 FieldNormalizer，带出规则的形状照 RelationsService。
 */
final class FormOps
{
    public const OPS = ['set_formula', 'set_serial_rule', 'set_fill'];

    /** 写进 ModifyOps 输出格式的那一段 */
    public const SPEC = <<<'SPEC'
    // ---- 表单聪明化（W3）----
    // 「这个要能算出来」「合计」「时长」「超期天数」：给某一项写公式（没有这一项就用 field 新建一个）。
    //   公式用 [字段名] 引用本表单的项；明细里的列写 [明细名-列名]，主表取明细要套 SUM / COUNT / AVERAGE；
    //   按月、按年推日期用 EDATE([日期],[月数])（一年写 12，往前写负数，绝不许当 30 天算），按天推用 DATEDELTA([日期],[天数])；日期差用 DAYS([结束], [开始])（天），整月、整年差用 DATEDIF([开始],[结束],"M"/"Y")，小时差 ROUND((TIMESTAMP([结束])-TIMESTAMP([开始]))/3600,2)，拿 TODAY() / NOW() 算超期天数、是否超期、已过多久的不能写进表单公式（只在填单时算一次，见 FormulaNormalizer::usesLiveNow），做到期预警报表；没有 DATEDIFF；formula 给 "" 表示去掉公式
    { "op": "set_formula", "formKey": "frm_x", "fieldId": "fld_9", "formula": "[数量] * [单价]" },
    { "op": "set_formula", "formKey": "frm_x", "field": { "label": "合计金额", "type": "number", "semantic": "money" }, "formula": "SUM([采购明细-金额])" },
    // 「编号按 DH + 日期 + 三位序号，每天从 1 开始」：没有流水号会在最前面建一个「编号」（每张表单最多一个）
    { "op": "set_serial_rule", "formKey": "frm_x", "prefix": "DH", "date": "yyyyMMdd", "digits": 3, "reset": "day" },
    // 「选了门店自动带出店长、电话」：fieldId 是「从别的单选」那一项（select_data）；from 是来源单据里的项名，to 是本单的项名
    //   本单没有 to 这一项会照来源的类型新建一个只读项；这一项还不是选择数据时，给 targetFormKey 一并改过去
    { "op": "set_fill", "formKey": "frm_x", "fieldId": "fld_2", "targetFormKey": "frm_store", "fills": [ { "from": "店长", "to": "店长" }, { "from": "联系电话", "to": "门店电话" } ] },
SPEC;

    public static function apply(BlueprintPatcher $p, Blueprint $blueprint, string $name, array $op): Blueprint
    {
        return match ($name) {
            'set_formula' => self::setFormula($p, $blueprint, $op),
            'set_serial_rule' => self::setSerialRule($p, $blueprint, $op),
            'set_fill' => self::setFill($p, $blueprint, $op),
        };
    }

    /** 新单据还没生成字段时，这条要求写进用途的说法（BlueprintPatcher::deferOnNewForm） */
    public static function describeDeferred(string $name, array $op, callable $named): string
    {
        return match ($name) {
            'set_formula' => '「'.trim((string) ($op['field']['label'] ?? $named($op['fieldId'] ?? ''))).'」自动算：'.mb_substr(trim((string) ($op['formula'] ?? '')), 0, 80),
            'set_serial_rule' => '编号自动生成（'.trim(implode(' + ', array_filter([
                trim((string) ($op['prefix'] ?? '')),
                trim((string) ($op['date'] ?? '')) !== '' ? '日期' : '',
                (int) ($op['digits'] ?? 0) > 0 ? $op['digits'].' 位序号' : '序号',
            ]))).'）',
            'set_fill' => '选了「'.$named($op['fieldId'] ?? '').'」自动带出：'.implode('、', array_map(
                static fn ($f): string => is_array($f) ? (string) ($f['to'] ?? $f['from'] ?? '') : '',
                is_array($op['fills'] ?? null) ? $op['fills'] : [],
            )),
            default => '',
        };
    }

    // ---------- 公式 ----------

    private static function setFormula(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $p->opsRequireForm($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $fields = self::fieldsOf($blueprint, $formKey, $formName);
        $formula = trim((string) ($op['formula'] ?? ''));
        $ref = trim((string) ($op['fieldId'] ?? ''));
        $spec = is_array($op['field'] ?? null) ? $op['field'] : [];
        $at = $ref !== '' ? self::find($fields, $ref) : null;

        if ($at === null && $spec !== []) {
            $at = self::find($fields, (string) ($spec['label'] ?? ''));
        }

        if ($at === null) {
            if ($ref !== '' && $spec === []) {
                throw PatchRejectedException::of(
                    "表单「{$formName}」里没有 {$ref} 这一项。",
                    'fieldId 用这张表单现有的：'.BlueprintPatcher::opsFieldList($fields).'；要新加一项就不写 fieldId，写 field: { label, type }。',
                );
            }

            if ($formula === '') {
                throw PatchRejectedException::of('set_formula 没给公式。', '写 formula，例如 "[数量] * [单价]"。');
            }

            $label = trim((string) ($spec['label'] ?? ''));

            if ($label === '') {
                throw PatchRejectedException::of('set_formula 要新建的那一项没有名字。', 'field.label 写上这一项叫什么，例如「合计金额」「工时（小时）」「超期天数」。');
            }

            // 没给 key 时 code 会按类型叫「number」，看不出是什么：给一个 calc_N
            $spec += ['type' => self::guessType($label, $formula), 'key' => 'calc_'.(count($fields) + 1)];
            unset($spec['formula']);
            [$fields, $added] = $p->opsAddFields($fields, [$spec], (string) ($op['afterFieldId'] ?? ''));
            $at = self::find($fields, (string) $added[0]['id']);
        }

        $target = $fields[$at];
        $label = (string) ($target['label'] ?? '');

        if ($formula === '') {
            $settings = is_array($target['specialSettings'] ?? null) ? $target['specialSettings'] : [];

            if (($settings['defaultMode'] ?? '') !== 'formula') {
                throw PatchRejectedException::of("「{$label}」本来就没有公式。");
            }

            unset($settings['defaultFormulaText']);
            $settings['defaultMode'] = 'none';
            $fields[$at]['specialSettings'] = $settings;
            $fields[$at]['readonly'] = false;
            $p->opsNote('info', 'modify.formula_cleared', "表单「{$formName}」的「{$label}」不再自动算，改回由人填。");

            return $p->opsPutFields($blueprint, $formKey, $fields);
        }

        // 先把这一项原来的公式拿掉再翻译：翻不过去时不能拿旧公式冒充「设上了」
        $work = $fields;
        $cleared = is_array($work[$at]['specialSettings'] ?? null) ? $work[$at]['specialSettings'] : [];
        unset($cleared['defaultFormulaText']);
        $cleared['defaultMode'] = 'none';
        $work[$at]['specialSettings'] = $cleared;
        $notes = (new FormulaNormalizer)->apply($work, [(string) $target['id'] => self::childRefs($formula, $work)]);
        $after = $work[$at];

        if (($after['specialSettings']['defaultMode'] ?? '') !== 'formula' || trim((string) ($after['specialSettings']['defaultFormulaText'] ?? '')) === '') {
            $why = $notes === [] ? '公式没能对上字段' : \App\Support\Text::rtrim(implode('；', array_column($notes, 'message')), '。');

            throw PatchRejectedException::of(
                "「{$label}」的公式没设上：{$why}。",
                '用 [字段名] 引用这张表单的项（明细里的列写 [明细名-列名]，主表取明细要套 SUM），只能用这些函数：'
                .implode('、', FormulaNormalizer::ALLOWED_FUNCTIONS).'。可引用的项：'.BlueprintPatcher::opsFieldList($fields).'。',
            );
        }

        $p->opsNote('info', 'modify.formula_set', "表单「{$formName}」的「{$label}」改为自动算：".$after['specialSettings']['defaultFormulaText'].'（算出来的值不让人改）。');

        return $p->opsPutFields($blueprint, $formKey, $work);
    }

    /**
     * 明细里的列模型常写 [明细名-列名]（提示词也这么教），FormulaNormalizer 认的是 code / 名字：先换成列的 code，
     * 同名列在别的明细里也有时这样才不会对错。也认「明细名.列名」「明细名的列名」。
     */
    private static function childRefs(string $formula, array $fields): string
    {
        $byId = array_column($fields, null, 'id');

        return (string) preg_replace_callback('/\[([^\]\r\n]+)\]/u', static function (array $m) use ($fields, $byId): string {
            $token = trim($m[1]);

            foreach ($fields as $f) {
                $parent = $byId[(string) ($f['parentId'] ?? '')] ?? null;

                if ($parent === null) {
                    continue;
                }

                foreach (['-', '.', '的', '－', '—'] as $sep) {
                    foreach ([(string) $parent['label'], (string) $parent['code']] as $p) {
                        foreach ([(string) $f['label'], (string) $f['code']] as $c) {
                            if ($token === $p.$sep.$c) {
                                return '['.$f['code'].']';
                            }
                        }
                    }
                }
            }

            return $m[0];
        }, $formula);
    }

    /** 新建的计算项用什么类型：判断类（是否 / 状态）是文字，日期推算是日期，其余是数字 */
    private static function guessType(string $label, string $formula): string
    {
        if (preg_match('/^\s*IF\s*\(.*"[^"]*"\s*,\s*"[^"]*"\s*\)\s*$/us', $formula) === 1 || preg_match('/^(是否|状态)|状态$/u', $label) === 1) {
            return 'input_text';
        }

        // EDATE / DATEDELTA 推出来的是日期；外面再套一层取天数、月数、年份的就是数字
        $date = preg_match('/\b(?:DATEDELTA|EDATE)\s*\(/iu', $formula) === 1
            && preg_match('/^\s*(?:DAYS|DATEDIF|YEAR|MONTH|DAY|TIMESTAMP|ROUND|TIMECOMPARE)\s*\(/iu', $formula) !== 1;
        if ($date || preg_match('/(日期|到期日|截止日)$/u', $label) === 1) {
            return 'date_time';
        }

        return 'number';
    }

    // ---------- 流水号 ----------

    private static function setSerialRule(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $p->opsRequireForm($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $fields = self::fieldsOf($blueprint, $formKey, $formName);
        $serials = array_keys(array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'serial_number'));
        $ref = trim((string) ($op['fieldId'] ?? ''));
        $at = $ref !== '' ? self::find($fields, $ref) : ($serials[0] ?? null);
        $created = false;

        if ($at !== null && ($fields[$at]['type'] ?? '') !== 'serial_number') {
            if ($serials !== []) {
                throw PatchRejectedException::of(
                    "表单「{$formName}」已经有流水号「".$fields[$serials[0]]['label'].'」了，每张表单只能有一个。',
                    '直接对它 set_serial_rule（不写 fieldId 或写它的 id）。',
                );
            }

            // 手填的「单号 / 编号」改成系统自动编号
            $changes = [];
            $fields[$at] = FieldMutator::apply($fields[$at], ['type' => 'serial_number'], $changes);
        }

        if ($at === null) {
            [$fields, $added] = $p->opsAddFields($fields, [['key' => 'serial_no', 'label' => trim((string) ($op['label'] ?? '')) ?: '编号', 'type' => 'serial_number']]);
            $at = self::find($fields, (string) $added[0]['id']);
            // 编号放最前面
            $moved = $fields[$at];
            unset($fields[$at]);
            $fields = array_values([$moved, ...$fields]);
            $at = 0;
            $created = true;
        }

        $rules = [];
        $seq = 0;
        $prefix = mb_substr(trim((string) ($op['prefix'] ?? '')), 0, 12);

        if ($prefix !== '') {
            $rules[] = ['id' => 'rule_'.(++$seq).'_w3', 'type' => 'literal', 'value' => $prefix];
        }

        $date = trim((string) ($op['date'] ?? ''));

        if ($date !== '' && $date !== 'none') {
            $rules[] = ['id' => 'rule_'.(++$seq).'_w3', 'type' => 'date', 'formatMode' => 'preset',
                'preset' => in_array($date, ['yyyy', 'yyyyMM', 'yyyyMMdd'], true) ? $date : 'yyyyMMdd'];
        }

        $reset = (string) ($op['reset'] ?? ($date === 'yyyyMMdd' ? 'day' : ($date === 'yyyyMM' ? 'month' : ($date === 'yyyy' ? 'year' : 'none'))));
        $rules[] = ['id' => 'rule_'.(++$seq).'_w3', 'type' => 'counter',
            'digits' => max(1, min(12, (int) ($op['digits'] ?? 4))),
            'fixedDigits' => true,
            'resetCycle' => in_array($reset, ['none', 'day', 'month', 'year'], true) ? $reset : 'none',
            'initialValue' => 1,
        ];

        $settings = is_array($fields[$at]['specialSettings'] ?? null) ? $fields[$at]['specialSettings'] : [];
        $settings['rules'] = $rules;
        $fields[$at]['specialSettings'] = $settings;

        $sample = implode('-', array_map(static fn (array $r): string => match ($r['type']) {
            'literal' => $r['value'],
            'date' => match ($r['preset']) { 'yyyy' => '2026', 'yyyyMM' => '202612', default => '20261217' },
            default => str_pad('1', $r['digits'], '0', STR_PAD_LEFT),
        }, $rules));
        $resetText = ['day' => '，每天从 1 开始', 'month' => '，每月从 1 开始', 'year' => '，每年从 1 开始'][$rules[count($rules) - 1]['resetCycle']] ?? '';

        $p->opsNote('info', 'modify.serial_set', "表单「{$formName}」".($created ? '最前面加了「'.$fields[$at]['label'].'」，' : '的「'.$fields[$at]['label'].'」').'提交时自动编号，样子像 '.$sample.$resetText.'（提交后才生成，不能手改）。');

        return $p->opsPutFields($blueprint, $formKey, $fields);
    }

    // ---------- 带出 ----------

    private static function setFill(BlueprintPatcher $p, Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $p->opsRequireForm($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $fields = self::fieldsOf($blueprint, $formKey, $formName);
        $at = self::find($fields, (string) ($op['fieldId'] ?? ''));

        if ($at === null) {
            throw PatchRejectedException::of(
                "表单「{$formName}」里没有 ".($op['fieldId'] ?? '').' 这一项。',
                'fieldId 写「从别的单选」那一项：'.BlueprintPatcher::opsFieldList($fields, ['select_data']).'。',
            );
        }

        $holder = $fields[$at];
        $settings = is_array($holder['specialSettings'] ?? null) ? $holder['specialSettings'] : [];
        $target = trim((string) ($op['targetFormKey'] ?? ($settings['__targetFormKey'] ?? '')));

        if ($target !== '' && $blueprint->findColumn($target) === null) {
            foreach ($blueprint->formColumns() as $c) {
                if ((string) ($c['name'] ?? '') === \App\Support\Text::trim($target, ' 「」')) {
                    $target = (string) $c['key'];
                }
            }
        }

        if (($holder['type'] ?? '') !== 'select_data') {
            if ($target === '' || ! $blueprint->isFormColumn($target)) {
                throw PatchRejectedException::of(
                    '「'.($holder['label'] ?? '').'」现在是手填的，不是从别的单据里选，带不出东西。',
                    '同一条 set_fill 里写 targetFormKey（来源单据的 key），会一并把它改成从那张单据里选。',
                );
            }

            $changes = [];
            $holder = FieldMutator::apply($holder, ['type' => 'select_data', 'relation' => ['targetFormKey' => $target]], $changes);
            $fields[$at] = $holder;
            $settings = is_array($holder['specialSettings'] ?? null) ? $holder['specialSettings'] : [];
            [$fields] = BlueprintPatcher::withoutCarriesInto($fields, (string) $holder['id']);
        }

        if ($target === '' || ! $blueprint->isFormColumn($target)) {
            throw PatchRejectedException::of('「'.($holder['label'] ?? '').'」不知道是从哪张单据里选的。', '写 targetFormKey（来源单据的 key）。');
        }

        $source = $blueprint->fields($target);
        $sourceName = (string) ($blueprint->findColumn($target)['name'] ?? $target);
        $wanted = array_values(array_filter(is_array($op['fills'] ?? null) ? $op['fills'] : [], 'is_array'));

        if ($wanted === []) {
            throw PatchRejectedException::of('set_fill 没说要带出哪几项。', 'fills 写 [{ "from": "来源单据里的项", "to": "本单的项" }]。');
        }

        $rules = is_array($settings['mappingRules'] ?? null) ? array_values(array_filter($settings['mappingRules'], 'is_array')) : [];
        $done = [];
        $created = [];

        foreach ($wanted as $i => $fill) {
            $from = trim((string) ($fill['from'] ?? ''));
            $to = trim((string) ($fill['to'] ?? $from));
            $sAt = self::find($source, $from);

            if ($sAt === null || ($source[$sAt]['parentId'] ?? null) !== null) {
                throw PatchRejectedException::of(
                    "「{$sourceName}」里没有「{$from}」这一项，带不出来。",
                    'from 用「'.$sourceName.'」现有的项：'.BlueprintPatcher::opsFieldList(array_filter($source, static fn (array $f): bool => ($f['parentId'] ?? null) === null)).'。',
                );
            }

            $src = $source[$sAt];
            $tAt = self::find($fields, $to);

            if ($tAt === null) {
                $type = (string) ($src['type'] ?? 'input_text');
                $type = in_array($type, ['subform', 'serial_number', 'select_data', 'divider', 'tabs', 'query', 'rich_text'], true) ? 'input_text' : $type;
                $spec = ['key' => 'fill_'.($i + 1), 'label' => $to, 'type' => $type, 'readonly' => true];

                if (FieldTypeVocabulary::supportsOptions($type)) {
                    $spec['options'] = FieldMutator::optionLabels($src);
                }

                [$fields, $added] = $p->opsAddFields($fields, [$spec], (string) $holder['id']);
                $tAt = self::find($fields, (string) $added[0]['id']);
                $created[] = $to;
            }

            $dst = $fields[$tAt];
            $rules = array_values(array_filter($rules, static fn (array $r): bool => (string) ($r['targetFieldId'] ?? '') !== (string) $dst['id']));
            $rules[] = [
                'id' => 'map_w3_'.substr(md5($src['id'].$dst['id']), 0, 8),
                'sourceFieldId' => (string) $src['id'],
                'sourceDisplayPath' => (string) $src['label'],
                'sourceType' => (string) $src['type'],
                'targetFieldId' => (string) $dst['id'],
                'targetFieldLabel' => (string) $dst['label'],
            ];
            $done[] = '「'.$src['label'].'」→「'.$dst['label'].'」';
        }

        $hAt = self::find($fields, (string) $holder['id']);
        $hs = is_array($fields[$hAt]['specialSettings'] ?? null) ? $fields[$hAt]['specialSettings'] : [];
        $hs['__targetFormKey'] = $target;
        $hs['sourceFormName'] = $sourceName;
        $hs['mappingRules'] = $rules;
        $hs['processConfigured'] = true;
        unset($hs['__mappingRules']);
        $fields[$hAt]['specialSettings'] = $hs;

        $p->opsNote('info', 'modify.fill_set', "表单「{$formName}」选了「".$holder['label'].'」会自动带出：'.implode('、', $done)
            .($created !== [] ? '（本单新加了「'.implode('」「', $created).'」，带出来的不让改）' : '').'。');

        return $p->opsPutFields($blueprint, $formKey, $fields);
    }

    // ---------- 小工具 ----------

    /** @return array<int, array> */
    private static function fieldsOf(Blueprint $blueprint, string $formKey, string $formName): array
    {
        if ($blueprint->form($formKey) === null) {
            throw PatchRejectedException::of("表单「{$formName}」还没有生成字段，改不了。");
        }

        return array_values($blueprint->fields($formKey));
    }

    /** 按编号、code、名字找一项（只认一字不差，名字重复时不猜） */
    public static function find(array $fields, string $ref): ?int
    {
        $ref = \App\Support\Text::trim($ref, " 「」\"'");

        if ($ref === '') {
            return null;
        }

        foreach (['id', 'code', 'label'] as $key) {
            $hits = array_keys(array_filter($fields, static fn (array $f): bool => (string) ($f[$key] ?? '') === $ref));

            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }
}

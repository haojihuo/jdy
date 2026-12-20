<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldMutator;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 客户在对话里对一条自动生成规则说的话（set_doc_rule 的内容），按名字落到字段上：
 * 「只有不合格的才生成」→ 生成条件；「把门店和问题描述带过去」→ 字段对应；「生成后把巡检单的状态改成已下发」→ 回写。
 *
 * 认不出的项直接驳回并列出能用的（模型下一轮能改对）；目标单据里没有要带过去的那一项时照来源的类型新建一项
 * （有 $addField 时；规则挂在还没生成字段的新单据上时先记着，等字段生成后在 settle 里再落）。
 */
final class DocRuleWish
{
    private const OP_ALIASES = [
        '=' => 'eq', '==' => 'eq', 'is' => 'eq', '等于' => 'eq', '是' => 'eq',
        '!=' => 'ne', '<>' => 'ne', 'not' => 'ne', '不等于' => 'ne', '不是' => 'ne',
        '>' => 'gt', '>=' => 'gte', '<' => 'lt', '<=' => 'lte',
        '为空' => 'empty', '没填' => 'empty', 'is_empty' => 'empty',
        '不为空' => 'not_empty', '填了' => 'not_empty', 'filled' => 'not_empty',
        // 复测 F6 · S2：「其中之一」——平台没有 in，由 DocRuleConditions::anyOf 改写
        'in' => 'eq', 'any' => 'eq', 'one_of' => 'eq', '其中之一' => 'eq', '属于' => 'eq', '或' => 'eq',
    ];

    /**
     * @param  array<string, mixed>  $rule  已 normalize
     * @param  array<string, mixed>  $wish  set_doc_rule 的内容
     * @param  (callable(Blueprint, string, array): array{0: Blueprint, 1: array<string, mixed>})|null  $addField
     *         在某张单据里照 spec 新建一项，返回 [新蓝图, 新建的那一项]
     * @return array{0: Blueprint, 1: array<string, mixed>, 2: list<string>, 3: list<string>}  [蓝图, 规则, 说明, 没带成的项]
     *
     * @throws PatchRejectedException
     */
    public static function apply(Blueprint $bp, array $rule, array $wish, ?callable $addField = null, bool $lenient = false): array
    {
        $notes = [];
        $skipped = [];
        $src = (string) $rule['source'];
        $dst = (string) $rule['target'];
        $srcName = DocRules::formName($bp, $src);
        $dstName = DocRules::formName($bp, $dst);

        if (isset($wish['name']) && trim((string) $wish['name']) !== '') {
            $rule['name'] = mb_substr(trim((string) $wish['name']), 0, 60);
        }
        if (isset($wish['when'])) {
            $when = strtolower(trim((string) $wish['when']));
            $rule['trigger'] = match ($when) {
                'rejected', 'reject', 'back', '退回', '不通过' => 'rejected',
                'manual', 'button', '手工', '手动' => 'manual',
                default => 'approved',
            };
            $rule['wanted_auto'] = $rule['trigger'] !== 'manual';
            if ($rule['trigger'] !== 'manual' && ! DocRules::isFlow($bp, $src)) {
                $notes[] = $srcName.'不走审批：平台只在审批流程结束时自动生成，先做成在'.$srcName.'列表上勾选（可以一次勾多张）后点「生成」，生成的是草稿。'
                    .'要全自动只能让'.$srcName.'走审批：系统还没发布时可以把它改成要审批的单据；已经发布的单据平台改不了类型。';
            }
        }
        if (isset($wish['submit'])) {
            $rule['submit_mode'] = in_array($wish['submit'], ['draft', '草稿', false], true) ? 'draft' : 'submit';
        }
        if (array_key_exists('auto_map', $wish)) {
            $rule['auto_map'] = (bool) $wish['auto_map'];
        }

        $srcFields = $bp->fields($src);
        $dstFields = $bp->fields($dst);
        $structural = array_intersect_key($wish, array_flip(['only_if', 'carry', 'no_carry', 'per_row', 'writeback', 'allow_blank']));

        // 新单据还没有填写项：先记着，等字段生成后（产物阶段 settle）再落
        if ($structural !== [] && ($srcFields === [] || $dstFields === [])) {
            $rule['pending'] = array_replace(is_array($rule['pending'] ?? null) ? $rule['pending'] : [], $structural);
            $notes[] = '「'.$rule['name'].'」要带过去哪几项、什么条件生成，等'.($dstFields === [] ? $dstName : $srcName).'的填写项生成好以后再配上。';

            return [$bp, $rule, $notes, []];
        }

        // 复测 F13（HK13 阻塞②）：挂起后补配（$lenient，没有模型可以重来）时逐项处理：某一项配不上只跳过这一项、照实说，
        // 其余照配；以前「数量」不存在一项抛错，条件连同整句一起丢了，建出一条没有条件、勾哪张都生成的规则
        if ($lenient && array_key_exists('per_row', $wish)) {
            try {
                [$bp, $rule] = self::apply($bp, $rule, ['per_row' => $wish['per_row']]);
            } catch (PatchRejectedException $e) {
                $skipped[] = '「'.$rule['name'].'」没按明细一行生成一张：'.\App\Support\Text::rtrim($e->getMessage(), '。').'。';
            }
            unset($wish['per_row']);
        }

        if (array_key_exists('per_row', $wish)) {
            $ref = $wish['per_row'];
            if ($ref === false || $ref === null || $ref === '') {
                $rule['split'] = 'record';
                $rule['row_subform'] = null;
            } else {
                $sub = DocRuleFields::find(DocRuleFields::subforms($srcFields), is_string($ref) ? $ref : '');
                $subs = DocRuleFields::subforms($srcFields);
                if ($sub === null && count($subs) === 1 && $ref === true) {
                    $sub = $subs[0];
                }
                if ($sub === null) {
                    throw PatchRejectedException::of(
                        "「{$srcName}」里没有「".(is_string($ref) ? $ref : '').'」这张明细，没法一行生成一张。',
                        $subs === [] ? "「{$srcName}」没有明细，不能按行生成；去掉 per_row。" : 'per_row 写明细的名字：'.implode('、', array_map(static fn (array $f): string => (string) $f['label'], $subs)).'。',
                    );
                }
                $rule['split'] = 'row';
                $rule['row_subform'] = (string) $sub['id'];
            }
        }

        if (array_key_exists('only_if', $wish)) {
            $rule['conditions'] = self::conditions($srcFields, $srcName, is_array($wish['only_if']) ? $wish['only_if'] : []);
        }

        foreach (is_array($wish['no_carry'] ?? null) ? $wish['no_carry'] : [] as $ref) {
            $f = DocRuleFields::find($dstFields, $ref);
            if ($f === null) {
                continue; // 本来就没有，不用驳回
            }
            $rule['no_carry'][] = (string) $f['id'];
            $rule['mappings'] = array_values(array_filter($rule['mappings'], static fn (array $m): bool => $m['target'] !== (string) $f['id']));
            $rule['subforms'] = array_values(array_filter($rule['subforms'], static fn (array $s): bool => $s['target'] !== (string) $f['id']));
        }
        $rule['no_carry'] = array_values(array_unique($rule['no_carry']));

        foreach (is_array($wish['carry'] ?? null) ? $wish['carry'] : [] as $item) {
            // F5（HK5 H5）：某一项类型对不上、或是明细里的一项要带成一项 —— 这一项不带，照实列进「没做到的」，
            // 其余照配；不再为一项整条驳回、让模型重写整批（一轮约 8 点，试三次不成就整条落空）
            try {
                [$bp, $rule, $more] = self::carry($bp, $rule, is_array($item) ? $item : ['from' => (string) $item], $addField);
                $notes = [...$notes, ...$more];
            } catch (DocRuleSkip $e) {
                $skipped[] = '「'.$rule['name'].'」没把'.\App\Support\Text::rtrim($e->getMessage(), '。').'，这一项先没带；'.$e->hint;
                $rule = self::noAutoFor($rule, $bp->fields($dst), $item);
            } catch (PatchRejectedException $e) {
                if (! $lenient) {
                    throw $e;
                }
                $skipped[] = '「'.$rule['name'].'」：'.\App\Support\Text::rtrim($e->getMessage(), '。').'，这一项先没带。';
                $rule = self::noAutoFor($rule, $bp->fields($dst), $item);
            }
        }

        // 客户亲口说「××可以先空着」：只有这时才把目标里的必填项改成选填（不替客户放宽校验）
        foreach (is_array($wish['allow_blank'] ?? null) ? $wish['allow_blank'] : [] as $ref) {
            $fields = $bp->fields($dst);
            $f = DocRuleFields::find($fields, $ref);
            if ($f === null && $lenient) {
                $skipped[] = '「'.$rule['name'].'」：「'.$dstName.'」里没有「'.(is_scalar($ref) ? (string) $ref : '').'」，没法按您说的先空着。';

                continue;
            }
            if ($f === null) {
                throw PatchRejectedException::of(
                    "「{$dstName}」里没有「".(is_scalar($ref) ? (string) $ref : '')."」。",
                    'allow_blank 写'.$dstName.'里的项名：'.implode('、', array_slice(array_map(static fn (array $x): string => (string) $x['label'], array_filter($fields, static fn (array $x): bool => ($x['required'] ?? false) === true)), 0, 12)).'。',
                );
            }
            if (($f['required'] ?? false) !== true) {
                continue;
            }
            foreach ($fields as $i => $x) {
                if ((string) $x['id'] === (string) $f['id']) {
                    $fields[$i]['required'] = false;
                }
            }
            $bp = $bp->with('forms.'.$dst.'.fieldSchema', array_values($fields));
            $rule['left_blank'][] = (string) $f['label'];
            $notes[] = $dstName.'的「'.$f['label'].'」按你说的改成了可以先空着（原来是必填），生成出来的单子由后面的人补。';
        }
        $rule['left_blank'] = array_values(array_unique($rule['left_blank']));

        if (array_key_exists('writeback', $wish)) {
            try {
                [$bp, $rule, $more] = self::writebacks($bp, $rule, is_array($wish['writeback']) ? $wish['writeback'] : []);
                $notes = [...$notes, ...$more];
            } catch (PatchRejectedException $e) {
                if (! $lenient) {
                    throw $e;
                }
                $skipped[] = '「'.$rule['name'].'」的回填没配上：'.\App\Support\Text::rtrim($e->getMessage(), '。').'。';
            }
        }

        unset($rule['pending']);

        return [$bp, $rule, $notes, $skipped];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  list<mixed>  $items
     * @return list<array{field: string, op: string, value: string}>
     *
     * @throws PatchRejectedException
     */
    private static function conditions(array $fields, string $srcName, array $items): array
    {
        $root = DocRuleFields::root($fields);
        $out = [];
        foreach ($items as $c) {
            if (! is_array($c)) {
                continue;
            }
            $f = DocRuleFields::find($root, $c['field'] ?? '');
            if ($f === null) {
                $inRow = DocRuleFields::find($fields, $c['field'] ?? '');
                throw PatchRejectedException::of(
                    "「{$srcName}」主表里没有「".($c['field'] ?? '').'」这一项'.($inRow !== null ? '（它在明细里，生成条件只能用主表的项）' : '').'。',
                    'only_if 的 field 用「'.$srcName.'」主表的项：'.BlueprintPatcher::opsFieldList($root).'。',
                );
            }
            $value = is_scalar($c['value'] ?? null) ? trim((string) $c['value']) : (is_array($c['value'] ?? null) ? implode('、', array_filter(array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $c['value']))) : '');
            $raw = trim((string) ($c['op'] ?? ''));
            $op = self::OP_ALIASES[$raw] ?? (in_array($raw, DocRuleFields::OPS, true) ? $raw : ($value === '' ? 'not_empty' : 'eq'));
            // 复测 F6 · S2：一个值里写了几个选项（「拒收、让步接收」）= 其中之一，拆开逐个核对，最后统一改写
            $options = DocRuleFields::options($f);
            $parts = $op === 'eq' && $options !== [] && ! in_array($value, $options, true)
                ? array_values(array_filter(array_map('trim', preg_split('/\s*(?:、|或者?|\/|,|，|以及|和|及)\s*/u', $value) ?: []))) : [];
            if (count($parts) > 1 && array_diff($parts, $options) === []) {
                foreach ($parts as $part) {
                    $out[] = ['field' => (string) $f['id'], 'op' => 'eq', 'value' => $part];
                }

                continue;
            }
            $problem = DocRuleCheck::conditionProblem($f, $op, $value);
            if ($problem !== null) {
                $options = DocRuleFields::options($f);
                throw PatchRejectedException::of(
                    '生成条件：'.$problem.'。',
                    $options !== [] ? 'value 写「'.$f['label'].'」的一个选项：'.implode('、', $options).'。' : 'op 用 eq / ne / empty / not_empty，数字项还能用 gt / gte / lt / lte。',
                );
            }
            $out[] = ['field' => (string) $f['id'], 'op' => $op, 'value' => in_array($op, ['empty', 'not_empty'], true) ? '' : $value];
        }

        // 复测 F6 · S2：同一项几个 eq =「其中之一」（平台是「全部满足」）→ 改写；改写完还矛盾就驳回，不能配一条永远不触发的规则
        [$out] = DocRuleConditions::anyOf($out, DocRuleFields::byId($root));
        $conflict = DocRuleConditions::conflict($out, DocRuleFields::byId($root));
        if ($conflict !== null) {
            throw PatchRejectedException::of(
                '生成条件：'.$conflict.'。',
                '同一项要「其中之一」时，在 only_if 里给这一项写几条 eq（系统会改写成平台支持的写法）；不要给同一项写互相矛盾的条件。',
            );
        }

        return array_slice($out, 0, 10);
    }

    /**
     * 一项「带过去」：{from, to} 从来源某一项带到目标某一项；{to, value} 填固定值；{to, now: true} 填生成时间；只写 from 表示目标里同名的那一项。
     *
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $item
     * @return array{0: Blueprint, 1: array<string, mixed>, 2: list<string>}
     *
     * @throws PatchRejectedException
     */
    private static function carry(Blueprint $bp, array $rule, array $item, ?callable $addField): array
    {
        $src = (string) $rule['source'];
        $dst = (string) $rule['target'];
        $srcName = DocRules::formName($bp, $src);
        $dstName = DocRules::formName($bp, $dst);
        $srcFields = $bp->fields($src);
        $dstFields = $bp->fields($dst);
        $byId = DocRuleFields::byId($srcFields);
        $notes = [];
        $fromRef = trim((string) ($item['from'] ?? ''));
        $toRef = trim((string) ($item['to'] ?? $fromRef));

        // 固定值 / 生成时间
        if ($fromRef === '' && (array_key_exists('value', $item) || ($item['now'] ?? false) === true)) {
            $to = DocRuleFields::find(DocRuleFields::root($dstFields), $toRef);
            if ($to === null) {
                throw PatchRejectedException::of(self::internalRef($toRef) ? "「{$dstName}」的主表里没找到要填的那一项。" : "「{$dstName}」里没有「{$toRef}」这一项。", 'to 用「'.$dstName.'」主表的项：'.BlueprintPatcher::opsFieldList(DocRuleFields::root($dstFields)).'。');
            }
            $source = ($item['now'] ?? false) === true ? ['kind' => 'now'] : ['kind' => 'const', 'value' => trim((string) $item['value'])];

            return [$bp, self::putMapping($rule, (string) $to['id'], $source), $notes];
        }

        $from = DocRuleFields::find($srcFields, $fromRef);
        if ($from === null) {
            // 复测 F14（HK14 · B4）：模型写的内部名（check_items、fld_3）不给客户看
            throw PatchRejectedException::of(
                self::internalRef($fromRef)
                    ? "「{$srcName}」的主表里没找到要带的那一项（可能在明细里，一张单有好几行，带不成一项），带不过去。"
                    : "「{$srcName}」里没有「{$fromRef}」这一项，带不过去。",
                'from 用「'.$srcName.'」现有的项：'.BlueprintPatcher::opsFieldList($srcFields).'。',
            );
        }

        // 一整张明细
        if (($from['type'] ?? '') === 'subform') {
            $to = DocRuleFields::find(DocRuleFields::subforms($dstFields), $toRef) ?? DocRuleFields::find(DocRuleFields::subforms($dstFields), (string) $from['label']);
            // F5（HK5 H5）：目标里没有这张明细时，和主表的项一样照来源新建一张（列照来源明细），不再驳回让模型重来一轮
            // （会话 65：一轮重试 8 点，驳回的提示本来就是「先建一张同样的明细再 carry」）
            if ($to === null && $addField !== null && ($toRef === $fromRef || DocRuleFields::find(DocRuleFields::root($dstFields), $toRef) === null)) {
                [$bp, $to, $made] = self::copySubform($bp, $dst, $src, $from, $toRef !== '' ? $toRef : (string) $from['label'], $addField);
                if ($to !== null) {
                    $dstFields = $bp->fields($dst);
                    $notes[] = "「{$dstName}」原来没有明细「{$to['label']}」，照{$srcName}的「{$from['label']}」新建了一张（{$made} 列），生成时整张带过去。";
                }
            }
            if ($to === null) {
                throw PatchRejectedException::of(
                    "「{$dstName}」里没有明细「{$toRef}」，整张明细带不过去。",
                    "先用 add_subform 在「{$dstName}」建一张同样的明细（列照「{$from['label']}」），再 carry。",
                );
            }
            $columns = [];
            $used = [];
            foreach (DocRuleFields::columnsOf($dstFields, (string) $to['id']) as $tc) {
                $hit = DocRuleFields::writable($tc) ? DocRuleMapper::pick($tc, DocRuleFields::columnsOf($srcFields, (string) $from['id']), '', $used) : null;
                if ($hit !== null) {
                    $used[(string) $hit['id']] = true;
                    $columns[] = ['target' => (string) $tc['id'], 'source' => (string) $hit['id']];
                }
            }
            if ($columns === []) {
                throw PatchRejectedException::of("明细「{$from['label']}」和「{$to['label']}」没有一列对得上。", '两边明细的列名要对得上（同名或同义），或者先改列名。');
            }
            $rule['subforms'] = array_values(array_filter($rule['subforms'], static fn (array $s): bool => $s['target'] !== (string) $to['id']));
            $rule['subforms'][] = ['target' => (string) $to['id'], 'source' => (string) $from['id'], 'columns' => $columns, 'by' => 'chat'];
            $rule['no_carry'] = array_values(array_diff($rule['no_carry'], [(string) $to['id']]));

            return [$bp, $rule, $notes];
        }

        $parent = DocRuleFields::parentSubform($from, $byId);
        $kind = 'root';
        if ($parent !== null) {
            if ($rule['split'] === 'row' && $rule['row_subform'] === $parent) {
                $kind = 'row';
            } else {
                $sub = (string) ($byId[$parent]['label'] ?? '');
                throw new DocRuleSkip(
                    "明细「{$sub}」里的「{$from['label']}」带过去：一张{$srcName}有好几行，带不成{$dstName}的一项",
                    "要的话可以说「每一行生成一张{$dstName}」或「把整张{$sub}带过去」。",
                );
            }
        }

        $to = DocRuleFields::find(DocRuleFields::root($dstFields), $toRef);
        if ($to === null && $toRef !== $from['label']) {
            $to = DocRuleFields::find(DocRuleFields::root($dstFields), (string) $from['label']);
        }

        if ($to === null) {
            if ($addField === null) {
                throw PatchRejectedException::of(self::internalRef($toRef) ? "「{$dstName}」的主表里没找到要填的那一项。" : "「{$dstName}」里没有「{$toRef}」这一项。", 'to 用「'.$dstName.'」主表的项：'.BlueprintPatcher::opsFieldList(DocRuleFields::root($dstFields)).'。');
            }
            $type = (string) ($from['type'] ?? 'input_text');
            $type = in_array($type, ['serial_number', 'rich_text'], true) ? 'input_text' : $type;
            $spec = ['key' => 'carried_'.substr(sha1($src.$from['id']), 0, 6), 'label' => $toRef !== '' ? $toRef : (string) $from['label'], 'type' => $type];
            if (FieldTypeVocabulary::supportsOptions($type)) {
                $spec['options'] = FieldMutator::optionLabels($from);
            }
            if ($type === 'select_data') {
                $spec['targetFormKey'] = (string) ($from['specialSettings']['__targetFormKey'] ?? '');
            }
            [$bp, $to] = $addField($bp, $dst, $spec);
            $notes[] = "「{$dstName}」原来没有「{$to['label']}」，照{$srcName}的「{$from['label']}」新加了一项，生成时带过去。";
        }

        if (! DocRuleFields::writable($to)) {
            throw PatchRejectedException::of("「{$dstName}」的「{$to['label']}」是系统自动编号，不能由别的单据填。", '换一项，或者不写这一条。');
        }
        // 复测 F20（HK20 · G-5）：目标那一项是「选回来源单」的关联项——平台生成时填不了，也不能劝客户把它改成别的填法（改了就不是关联了）
        if (! DocRuleFields::fits($from, $to) && (string) ($to['type'] ?? '') === 'select_data') {
            throw new DocRuleSkip(
                "「{$from['label']}」带进{$dstName}的「{$to['label']}」（这一项是选回{$srcName}的关联项，平台生成时填不了）",
                "生成出来的{$dstName}在「上查下查」里能看到是从哪张{$srcName}生成的；这一项保持原样就好，不用改。",
            );
        }
        if (! DocRuleFields::fits($from, $to)) {
            throw new DocRuleSkip(
                "「{$from['label']}」（".FieldTypeVocabulary::label((string) $from['type'])."）带进{$dstName}的「{$to['label']}」（".FieldTypeVocabulary::label((string) $to['type']).'）：类型对不上',
                "要的话说一声把{$dstName}的「{$to['label']}」改成和「{$from['label']}」同一种填法，再带过去。",
            );
        }

        // 复测 F14（HK14 · N3）：编号不能带名称（「设备编号」← 「设备名称」）——模型写的对应也按名字查
        if (DocRuleMapper::roleClash((string) $from['label'], (string) $to['label'])) {
            throw new DocRuleSkip(
                "「{$from['label']}」带进{$dstName}的「{$to['label']}」：一个是名称、一个是编号，不是同一样东西",
                "要带的话说「{$dstName}的「{$to['label']}」取{$srcName}的某某编号」。",
            );
        }

        $rule = self::putMapping($rule, (string) $to['id'], ['kind' => $kind, 'field' => (string) $from['id']]);

        return [$bp, $rule, $notes];
    }

    /**
     * F5（HK5 H5）：在目标单据上照来源明细新建一张同样的明细（只复制能填的列；编号、富文本按单行文字）。
     *
     * @param  array<string, mixed>  $from  来源明细字段
     * @return array{0: Blueprint, 1: array<string, mixed>|null, 2: int}
     */
    private static function copySubform(Blueprint $bp, string $dst, string $src, array $from, string $label, callable $addField): array
    {
        $children = [];
        foreach (DocRuleFields::columnsOf($bp->fields($src), (string) $from['id']) as $col) {
            if (! DocRuleFields::writable($col)) {
                continue;
            }
            $type = (string) ($col['type'] ?? 'input_text');
            $type = in_array($type, ['serial_number', 'rich_text'], true) ? 'input_text' : $type;
            if (! FieldTypeVocabulary::canBeSubformChild($type)) {
                continue;
            }
            $child = ['key' => 'carried_'.substr(sha1($src.$col['id']), 0, 6), 'label' => (string) ($col['label'] ?? ''), 'type' => $type];
            if (FieldTypeVocabulary::supportsOptions($type)) {
                $child['options'] = FieldMutator::optionLabels($col);
            }
            if ($type === 'select_data') {
                $child['targetFormKey'] = (string) ($col['specialSettings']['__targetFormKey'] ?? '');
            }
            if ($child['label'] !== '') {
                $children[] = $child;
            }
        }

        if ($children === []) {
            return [$bp, null, 0];
        }

        [$bp, $made] = $addField($bp, $dst, [
            'key' => 'carried_'.substr(sha1($src.$from['id']), 0, 6),
            'label' => $label,
            'type' => 'subform',
            'children' => $children,
        ]);

        $to = DocRuleFields::find(DocRuleFields::subforms($bp->fields($dst)), (string) ($made['label'] ?? $label));

        return [$bp, $to, $to === null ? 0 : count(DocRuleFields::columnsOf($bp->fields($dst), (string) $to['id']))];
    }

    /**
     * 复测 F14（HK14 · N3）：客户 / 模型点名要带进某一项、却没带成时，这一项也不让程序自动对应别的来源去填
     * （以前「原报修单号」要的「关联报修单」被跳过，自动对应又把验收单自己的编号填了进去，回复里一处说取了、一处说没带）。
     *
     * @param  array<string, mixed>  $rule
     * @param  list<array<string, mixed>>  $dstFields
     * @return array<string, mixed>
     */
    private static function noAutoFor(array $rule, array $dstFields, mixed $item): array
    {
        $ref = is_array($item) ? (string) ($item['to'] ?? $item['from'] ?? '') : (string) $item;
        $to = $ref !== '' ? DocRuleFields::find(DocRuleFields::root($dstFields), $ref) : null;
        if ($to === null) {
            return $rule;
        }
        $id = (string) $to['id'];
        $rule['mappings'] = array_values(array_filter($rule['mappings'], static fn (array $m): bool => (string) $m['target'] !== $id || ($m['by'] ?? '') === 'chat'));
        $rule['no_carry'] = array_values(array_unique([...$rule['no_carry'], $id]));

        return $rule;
    }

    /** 复测 F14（HK14 · B4）：check_items、fld_3、inventory_detail 这类内部名 */
    public static function internalRef(string $ref): bool
    {
        return preg_match('/^(?:fld|field|frm)_\w+$|^[A-Za-z][A-Za-z0-9]*_[A-Za-z0-9_]+$/', trim($ref)) === 1;
    }

    /** @param array<string, mixed> $rule @param array<string, mixed> $source */
    private static function putMapping(array $rule, string $target, array $source): array
    {
        $rule['mappings'] = array_values(array_filter($rule['mappings'], static fn (array $m): bool => $m['target'] !== $target));
        $rule['mappings'][] = ['target' => $target, 'source' => $source, 'by' => 'chat'];
        $rule['no_carry'] = array_values(array_diff($rule['no_carry'], [$target]));

        return $rule;
    }

    /**
     * 回写：[{field: 来源单据的项, value: "已下发" | "@now" | {from: 目标单据的项}, on: generated|approved|rejected}]。
     * 平台只回写来源主表的只读项：要写的那一项不是只读时改成只读（由程序写，不让人手改），并照实说。
     *
     * @param  array<string, mixed>  $rule
     * @param  list<mixed>  $items
     * @return array{0: Blueprint, 1: array<string, mixed>, 2: list<string>}
     *
     * @throws PatchRejectedException
     */
    private static function writebacks(Blueprint $bp, array $rule, array $items): array
    {
        $src = (string) $rule['source'];
        $dst = (string) $rule['target'];
        $srcName = DocRules::formName($bp, $src);
        $fields = $bp->fields($src);
        $root = DocRuleFields::root($fields);
        $dstRoot = DocRuleFields::byId(DocRuleFields::root($bp->fields($dst)));
        $notes = [];
        $groups = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $f = DocRuleFields::find($root, $item['field'] ?? '');
            if ($f === null) {
                throw PatchRejectedException::of(
                    "「{$srcName}」主表里没有「".($item['field'] ?? '').'」这一项，回写不了。',
                    'writeback 的 field 用「'.$srcName.'」主表的项：'.BlueprintPatcher::opsFieldList($root).'；没有合适的项就先 add_field 加一个（如「整改进度」）。',
                );
            }
            $raw = $item['value'] ?? '';
            if (is_array($raw)) {
                $t = DocRuleFields::find(array_values($dstRoot), $raw['from'] ?? '');
                $value = $t === null ? [] : ['kind' => 'target', 'field' => (string) $t['id']];
            } elseif ((string) $raw === '@now') {
                $value = ['kind' => 'now'];
            } else {
                $value = ['kind' => 'const', 'value' => trim((string) $raw)];
            }
            $on = in_array($item['on'] ?? null, ['approved', 'rejected'], true) ? (string) $item['on'] : 'generated';

            if (($f['readonly'] ?? false) !== true) {
                foreach ($fields as $i => $one) {
                    if (($one['id'] ?? '') === $f['id']) {
                        $fields[$i]['readonly'] = true;
                        $fields[$i]['required'] = false;
                    }
                }
                $f['readonly'] = true;
                $notes[] = "{$srcName}的「{$f['label']}」改成了只读：由自动生成回写，不再手填（平台只回写只读项）。";
            }
            $problem = DocRuleCheck::writebackProblem($f, $value, $dstRoot);
            if ($problem !== null) {
                throw PatchRejectedException::of('回写：'.$problem.'。', DocRuleFields::options($f) !== [] ? 'value 写「'.$f['label'].'」的一个选项：'.implode('、', DocRuleFields::options($f)).'。' : 'value 写要改成的文字；填时间写 "@now"；取目标单据的项写 { "from": "项名" }。');
            }
            $groups[$on][] = ['field' => (string) $f['id'], 'value' => $value];
        }

        $rule['writebacks'] = [];
        foreach ($groups as $on => $sets) {
            $rule['writebacks'][] = ['key' => 'w_'.$on, 'on' => $on, 'sets' => $sets];
        }

        return [$bp->with('forms.'.$src.'.fieldSchema', array_values($fields)), $rule, $notes];
    }
}

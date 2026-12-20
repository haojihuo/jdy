<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Artifacts\PrintLayout;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 打印模板的口语小改（W3 · 打印模板聪明化）：「打印的时候加个签字栏」「把明细打成表格」「标题改成××」
 * 「表头加上编号和日期」「备注放最下面」。在现有模板上改参数、按原来的版式重新展开；这张单据还没有模板时
 * 按它的长相选一个版式（有明细用「单据」，没有用「档案」）新建。
 *
 * 做不到的照实说（见 PlatformFacts / 知识库 print.*）：二维码要发布后在「二维码设置」里建码再拖进模板，
 * 审批时的手写签名进不了打印模板（签字栏是留白，打出来手签）。
 */
final class PrintOps
{
    public const OPS = ['update_print'];

    public const SPEC = <<<'SPEC'
    // ---- 打印小改（W3）：在现有打印模板上改，只写要改的键 ----
    // 「加个签字栏 / 底下留经办人、负责人签字」→ signatureLabels；「不要签字栏」→ []
    // 「把明细打成表格」→ subformFieldKey（明细的 code 或名字）；「明细只打这几列」→ subformColumnKeys
    // 「表头加上编号、日期」→ headerFieldKeys（完整的表头顺序）；「备注、结论放最下面」→ footerFieldKeys；「标题改成…」→ titleText
    // 二维码、审批时的手写签名放不进打印模板，照实说（签字栏是留白，打出来手签）
    { "op": "update_print", "formKey": "frm_x", "set": { "signatureLabels": ["经办人", "部门负责人", "分管领导"], "subformFieldKey": "items", "titleText": "采购申请单" } },
SPEC;

    private const KEYS = ['signatureLabels', 'subformFieldKey', 'subformColumnKeys', 'headerFieldKeys', 'footerFieldKeys', 'titleText', 'noSubform'];

    public static function apply(BlueprintPatcher $p, Blueprint $blueprint, string $name, array $op): Blueprint
    {
        [$formKey, $column] = $p->opsRequireForm($blueprint, $op);
        $formName = (string) ($column['name'] ?? $formKey);
        $set = is_array($op['set'] ?? null) ? $op['set'] : array_intersect_key($op, array_flip(self::KEYS));
        $set = array_intersect_key($set, array_flip(self::KEYS));

        if ($set === []) {
            throw PatchRejectedException::of(
                'update_print 没说要改什么。',
                'set 里只认：'.implode(' / ', self::KEYS).'。二维码、审批手写签名放不进打印模板，不要编别的键。',
            );
        }

        $fields = $blueprint->fields($formKey);
        $templates = $blueprint->printTemplates();
        $at = null;

        foreach ($templates as $i => $t) {
            if ((string) ($t['__columnKey'] ?? '') === $formKey && ($at === null || ($t['is_default'] ?? false))) {
                $at = $i;
            }
        }

        $hasSubform = array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'subform') !== [];
        $patternCode = $at !== null ? (string) ($templates[$at]['pattern_code'] ?? '') : ($hasSubform ? 'standard_document' : 'simple_record');
        $pattern = $p->opsPatterns()->print($patternCode);

        if ($pattern === null) {
            throw PatchRejectedException::of("打印骨架 {$patternCode} 不存在。", '先用 regenerate_print 选一个打印骨架。');
        }

        $params = $at !== null && is_array($templates[$at]['params'] ?? null) ? $templates[$at]['params'] : ['titleText' => $formName];
        $changes = [];

        if (array_key_exists('signatureLabels', $set)) {
            $labels = array_values(array_filter(array_map(static fn ($l): string => mb_substr(trim((string) $l), 0, 12), (array) $set['signatureLabels']), static fn (string $l): bool => $l !== ''));
            $params['signatureLabels'] = array_slice($labels, 0, 6);
            unset($params['__autoSignature']);
            $changes[] = $labels === [] ? '去掉了签字栏' : '底下加了签字栏：'.implode('、', $labels).'（打出来手签）';
        }

        if (array_key_exists('subformFieldKey', $set) || array_key_exists('subformColumnKeys', $set)) {
            $sub = trim((string) ($set['subformFieldKey'] ?? ($params['subformFieldKey'] ?? '')));
            $subField = null;

            foreach ($fields as $f) {
                if (($f['type'] ?? '') === 'subform' && ($sub === '' || in_array($sub, [(string) $f['code'], (string) $f['label'], (string) $f['id']], true))) {
                    $subField = $f;
                    break;
                }
            }

            if ($subField === null && $fields !== []) {
                throw PatchRejectedException::of(
                    "表单「{$formName}」没有明细（子表），没有可以打成表格的明细。",
                    '要先 add_subform 加一张明细，再把它打成表格。',
                );
            }

            if ($subField !== null) {
                $params['subformFieldKey'] = (string) $subField['code'];
                unset($params['noSubform']);
                $changes[] = '明细「'.$subField['label'].'」打成表格';
            }

            if (is_array($set['subformColumnKeys'] ?? null)) {
                $params['subformColumnKeys'] = array_values(array_map('strval', $set['subformColumnKeys']));
                $changes[] = '明细只打：'.implode('、', $params['subformColumnKeys']);
            }
        }

        if (($set['noSubform'] ?? false) === true) {
            $params['noSubform'] = true;
            $changes[] = '不打明细';
        }

        foreach (['headerFieldKeys' => '表头', 'footerFieldKeys' => '最下面'] as $key => $where) {
            if (is_array($set[$key] ?? null)) {
                $refs = array_values(array_map('strval', $set[$key]));
                $codes = [];

                foreach ($refs as $ref) {
                    $i = FormOps::find(array_values($fields), $ref);

                    if ($i === null && $fields !== []) {
                        throw PatchRejectedException::of(
                            "表单「{$formName}」里没有「{$ref}」这一项，放不进打印{$where}。",
                            '用这张表单现有的项：'.BlueprintPatcher::opsFieldList(array_values($fields)).'。',
                        );
                    }

                    $codes[] = $i === null ? $ref : (string) array_values($fields)[$i]['code'];
                }

                $params[$key] = $codes;
                $changes[] = $where.'放：'.implode('、', $refs);
            }
        }

        if (is_string($set['titleText'] ?? null) && trim($set['titleText']) !== '') {
            $params['titleText'] = mb_substr(trim($set['titleText']), 0, 40);
            $changes[] = '标题改成「'.$params['titleText'].'」';
        }

        $params = PrintLayout::enrich($blueprint, $formKey, $patternCode, $params);
        $entry = [
            '__columnKey' => $formKey,
            'form_name' => $formName,
            'pattern_code' => $patternCode,
            'name' => $at !== null ? (string) ($templates[$at]['name'] ?? $formName.'打印模板') : mb_substr($formName.'打印模板', 0, 128),
            'is_default' => $at !== null ? (bool) ($templates[$at]['is_default'] ?? true) : true,
            'params' => $params,
            'data' => $p->opsExpandPrint($pattern, $params, $fields, $formName),
        ];

        if ($at === null) {
            $templates[] = $entry;
        } else {
            $templates[$at] = $entry;
        }

        $p->opsNote('info', 'modify.print_updated', "表单「{$formName}」的打印样式：".implode('；', $changes).'。');

        return $blueprint->with('print_templates', $templates);
    }
}

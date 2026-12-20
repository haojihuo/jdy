<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 打印版式的「按单据长相补齐」（W3 · 打印模板聪明化）。
 *
 * 会话 42（60 张表）实测：60 个模板里 22 个是「档案」版式（标题 + 字段平铺 + 填表人 / 审核人），
 * 其中带明细子表的单据打出来没有明细（「缺子表 8」）；要审批的单据签字栏还是通用的「审核人」，
 * 不是流程里真实的那几步（车间主任、安全科、分管副总）。骨架本身不动，这里在展开前按单据补：
 *  - 单据有明细子表、骨架里没有明细区块：在表头后面插一张明细表格；
 *  - 有流水号的单据：编号排在表头第一个；
 *  - 要审批、用的是通用骨架：签字栏按审批步骤来（填表人 + 每一步的人）；
 *  - 口语改（PrintOps / update_print）：签字栏、明细表格、表头、标题都能直接改。
 *
 * 行业有法定样式的骨架（作业票、检查表、告知卡……）签字栏是法定叫法，不替换。
 */
final class PrintLayout
{
    /** 只有这几个通用骨架的签字栏会按审批步骤改写 */
    public const GENERIC = ['simple_record', 'standard_document'];

    /**
     * 展开时实际用的区块：骨架 + 参数里的签字栏 / 明细要求 + 按字段补的明细区块。
     *
     * @param  array<int, array>  $fields
     * @return list<array<string, mixed>>
     */
    public static function blocks(array $skeleton, array $params, array $fields): array
    {
        $blocks = array_values(array_filter(is_array($skeleton['blocks'] ?? null) ? $skeleton['blocks'] : [], 'is_array'));
        $types = array_column($blocks, 'type');

        // 明细：单据有子表、骨架没给明细区块，就插在表头后面（没有表头就插在标题后面）。noSubform=true 时不插
        $hasSubform = array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'subform' && ($f['parentId'] ?? null) === null) !== [];

        if ($hasSubform && ! in_array('subform_table', $types, true) && ! in_array('grid', $types, true) && ($params['noSubform'] ?? false) !== true) {
            $at = self::lastIndexOf($blocks, ['header_pairs', 'column_fields']) ?? self::lastIndexOf($blocks, ['title']) ?? -1;
            array_splice($blocks, $at + 1, 0, [['type' => 'subform_table', '__auto' => true]]);
        }

        if (($params['noSubform'] ?? false) === true) {
            $blocks = array_values(array_filter($blocks, static fn (array $b): bool => ($b['type'] ?? '') !== 'subform_table'));
        }

        // 签字栏：参数给了就用参数的（第一行签字栏换成它，没有就加在最后）；给了空数组表示不要签字栏
        if (array_key_exists('signatureLabels', $params) && is_array($params['signatureLabels'])) {
            $labels = array_values(array_filter(array_map(static fn ($l): string => trim((string) $l), $params['signatureLabels']), static fn (string $l): bool => $l !== ''));
            $at = self::lastIndexOf($blocks, ['signature_row'], true);

            if ($labels === []) {
                $blocks = array_values(array_filter($blocks, static fn (array $b): bool => ($b['type'] ?? '') !== 'signature_row'));
            } elseif ($at !== null) {
                $blocks[$at]['labels'] = $labels;
            } else {
                $blocks[] = ['type' => 'signature_row', 'labels' => $labels];
            }
        }

        return $blocks;
    }

    /**
     * 展开前按单据补参数：编号排第一、审批单据的签字栏按审批步骤。
     * 自动补的签字栏带 __autoSignature，审批改了以后重新展开会跟着换；人说过的（update_print）不动。
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function enrich(Blueprint $blueprint, string $formKey, string $patternCode, array $params): array
    {
        $fields = $blueprint->fields($formKey);

        // 编号放表头第一个：纸面上找单子先看编号
        $serial = null;
        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'serial_number' && ($field['parentId'] ?? null) === null) {
                $serial = (string) ($field['code'] ?? '');
                break;
            }
        }

        $header = array_values(array_map('strval', is_array($params['headerFieldKeys'] ?? null) ? $params['headerFieldKeys'] : []));

        if ($serial !== null && $serial !== '' && $header !== [] && ! in_array($serial, $header, true)) {
            $params['headerFieldKeys'] = [$serial, ...$header];
        } elseif ($serial !== null && $serial !== '' && $header !== [] && $header[0] !== $serial) {
            $params['headerFieldKeys'] = [$serial, ...array_values(array_diff($header, [$serial]))];
        }

        $auto = ($params['__autoSignature'] ?? false) === true;

        if (in_array($patternCode, self::GENERIC, true) && (! array_key_exists('signatureLabels', $params) || $auto)) {
            $labels = self::signaturesFromFlow($blueprint, $formKey);

            if ($labels !== []) {
                $params['signatureLabels'] = $labels;
                $params['__autoSignature'] = true;
            } elseif ($auto) {
                unset($params['signatureLabels'], $params['__autoSignature']);
            }
        }

        return $params;
    }

    /**
     * 审批单据的签字栏：填表人 + 审批每一步的人（「车间主任审批」→「车间主任」），最多 4 格。
     *
     * @return list<string>
     */
    public static function signaturesFromFlow(Blueprint $blueprint, string $formKey): array
    {
        $nodes = [];

        foreach ($blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') === $formKey) {
                $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];
            }
        }

        $labels = ['填表人'];

        foreach ($nodes as $node) {
            if (($node['type'] ?? '') !== 'approval') {
                continue;
            }

            $name = trim((string) preg_replace('/(审批|审核|批准|核准|确认|签字|会签|复核|意见)$/u', '', (string) ($node['name'] ?? '')));
            $name = $name !== '' ? $name : trim((string) ($node['name'] ?? ''));

            if ($name !== '' && ! in_array($name, $labels, true)) {
                $labels[] = $name;
            }
        }

        return count($labels) > 1 ? array_slice($labels, 0, 4) : [];
    }

    /** @param list<string> $types */
    private static function lastIndexOf(array $blocks, array $types, bool $first = false): ?int
    {
        $hit = null;

        foreach ($blocks as $i => $block) {
            if (in_array((string) ($block['type'] ?? ''), $types, true)) {
                if ($first) {
                    return $i;
                }
                $hit = $i;
            }
        }

        return $hit;
    }
}

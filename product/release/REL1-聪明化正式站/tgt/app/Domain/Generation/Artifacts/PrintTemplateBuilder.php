<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;

/**
 * 把「骨架 + 参数」展开成 print-service 认的 TemplateData。
 *
 * 前端有个 PTCF（Print Template Compact Format）压缩格式，但它只活在浏览器里：
 * ptcf-converter.ts 把它展开成 TemplateData 之后才发给接口，接口存的从来是 TemplateData。
 * 所以这里直接产出 TemplateData —— 让服务端生成的模板依赖浏览器跑一趟转换，
 * 等于把契约拆成两半，任何一边改了另一边都不知道。
 *
 * 契约要点（照 vueweb-master/.../form-print/editor/types/index.ts 与 preset_*.json）：
 *  - 版面是电子表格网格：cells[row][col]，没有「元素类型」这种东西。
 *  - 字段绑定用 fieldCode + fieldLabel（不是字段 id），子表列额外带 subformFieldId。
 *  - 合并区要同时写 merges[]（区域列表）和每个格子的 merge 标记：
 *    锚点格 {rows, cols}，被吃掉的格子 {parent: "行:列"}。少写子格标记，
 *    预览会把右边的内容挤到最左边。
 *  - paper.margins 单位是毫米，colWidths / rowHeights 单位是像素（96dpi，1mm ≈ 3.78px）。
 *    骨架里可以用 colsMm / heightMm 按毫米写，这里换成像素再落盘。
 *  - 子表明细不在主网格里排，而是放进 subformRegions[]，主网格在 anchorRow
 *    起的 spanRows 行留出占位。
 */
class PrintTemplateBuilder
{
    private const DEFAULT_ROW_HEIGHT = 28;

    private const LABEL_FILL = '#f8fafc';

    /** 需要整行留高的多行文本类型 */
    private const TALL_TYPES = ['textarea', 'rich_text', 'attachment', 'image'];

    /**
     * 打印预览认的系统占位标签（print-preview-dialog 的 sysByLabel）。
     * 静态文字里写 {{当前页码}} 这类不是字段，不能被解析成空串。
     */
    private const SYSTEM_TOKENS = ['当前页码', '总页数', '打印日期', '创建人', '填写人', '创建时间', '填写时间', '最后修改时间', '流水号'];

    /** 主网格的行 */
    private array $cells = [];

    private array $rowHeights = [];

    private array $merges = [];

    private array $subformRegions = [];

    private int $colCount = 4;

    private int $regionSeq = 0;

    /**
     * @param  array  $pattern  PatternCatalog 里的一条骨架
     * @param  array  $params  模型填的参数
     * @param  array<int, array>  $fields  该表单的扁平字段数组（蓝图形态）
     * @return array{data: array, notes: array<int, array>}
     */
    public function build(array $pattern, array $params, array $fields, string $formName): array
    {
        $skeleton = $pattern['skeleton'] ?? [];
        $notes = [];

        $this->cells = [];
        $this->rowHeights = [];
        $this->merges = [];
        $this->subformRegions = [];
        $this->regionSeq = 0;

        // 照纸质件量出来的版式用毫米写列宽（colsMm），普通骨架仍用像素（cols）
        $colWidths = isset($skeleton['colsMm'])
            ? $this->normalizeColWidths(array_map(
                fn ($mm): int => is_numeric($mm) ? $this->mmToPx((float) $mm) : 0,
                (array) $skeleton['colsMm'],
            ))
            : $this->normalizeColWidths($skeleton['cols'] ?? []);
        $this->colCount = count($colWidths);

        $index = $this->indexFields($fields);
        $title = trim((string) ($params['titleText'] ?? '')) ?: $formName;

        // W3：按单据补齐（有明细就印明细表、签字栏按参数 / 审批步骤），见 PrintLayout
        foreach (PrintLayout::blocks($skeleton, $params, $fields) as $block) {
            match ((string) ($block['type'] ?? '')) {
                'title' => $this->title($title, $block),
                'header_pairs' => $this->pairs(
                    // 表头一个字段都对不上时退化成前几个字段，否则整份模板是空的
                    $this->pickFields($index, $params['headerFieldKeys'] ?? [], $notes, $formName, true),
                    max(1, (int) ($block['columns'] ?? 2)),
                ),
                'subform_table' => $this->subformTable($index, $params, $notes, $formName, $block),
                // 备注区没给字段就是真的不需要，不退化
                'footer_block' => $this->footer($this->pickFields($index, $params['footerFieldKeys'] ?? [], $notes, $formName)),
                'signature_row' => $this->signatures($block['labels'] ?? []),
                'spacer' => $this->blankRow((int) ($block['height'] ?? 16)),
                'static_text' => $this->staticText($block),
                'column_fields' => $this->columnFields($index, $params, $block, $notes, $formName),
                'label_rows' => $this->labelRows($index, $params, $block, $notes, $formName),
                'checkbox_row' => $this->checkboxRow($index, $params, $block, $notes, $formName),
                'grid' => $this->grid($index, $params, $block, $notes, $formName),
                default => null,
            };
        }

        if ($this->cells === []) {
            $notes[] = $this->note('print.empty', "表单「{$formName}」的打印骨架没有展开出任何内容。");
        }

        // 设计器的边框是逐格可选的，不写就一根线都没有；照纸质表格描的版式要全框线
        if (($skeleton['borders'] ?? '') === 'all') {
            $this->applyBorders();
        }

        $data = [
            'cells' => $this->cells,
            'rowHeights' => $this->rowHeights,
            'colWidths' => $colWidths,
            'merges' => $this->merges,
            'printOptions' => $this->printOptions($skeleton['printOptions'] ?? []),
            'paper' => $this->paper($skeleton['paper'] ?? []),
        ];

        if ($this->subformRegions !== []) {
            $data['subformRegions'] = $this->subformRegions;
        }

        // 报告类版式的页眉页脚：封面不印，续页印「报告名 + 编号」
        foreach (['pageHeader', 'pageFooter'] as $zone) {
            $hf = $this->headerFooter($index, $params, $skeleton[$zone] ?? null);

            if ($hf !== null) {
                $data[$zone] = $hf;
            }
        }

        return ['data' => $data, 'notes' => $notes];
    }

    /** 展开后的自检。主要防合并区越界和子表锚点对不上。 */
    public static function validate(array $data, string $formName): ValidationResult
    {
        $result = new ValidationResult;
        $rows = count($data['cells'] ?? []);
        $cols = count($data['colWidths'] ?? []);

        if ($rows === 0 || $cols === 0) {
            $result->add(ValidationIssue::error(
                'print.no_cells',
                "表单「{$formName}」的打印模板是空的。",
                null,
            ));

            return $result;
        }

        foreach ($data['merges'] ?? [] as $merge) {
            if ((int) $merge['r2'] >= $rows || (int) $merge['c2'] >= $cols) {
                $result->add(ValidationIssue::error(
                    'print.merge_out_of_range',
                    "表单「{$formName}」的打印模板有合并区超出网格范围。",
                    null,
                ));
            }
        }

        foreach ($data['subformRegions'] ?? [] as $region) {
            $anchor = (int) ($region['anchorRow'] ?? -1);
            $span = (int) ($region['spanRows'] ?? 0);

            if ($anchor < 0 || $anchor + $span > $rows) {
                $result->add(ValidationIssue::error(
                    'print.subform_anchor',
                    "表单「{$formName}」的明细表格锚点行超出网格范围。",
                    null,
                ));
            }

            // 两级表头的合并区活在区段自己的坐标系里，越界同样会把表头印错位
            $regionRows = count($region['cells'] ?? []);
            $regionCols = count($region['colWidths'] ?? []);

            foreach ($region['merges'] ?? [] as $merge) {
                if ((int) $merge['r2'] >= $regionRows || (int) $merge['c2'] >= $regionCols) {
                    $result->add(ValidationIssue::error(
                        'print.subform_merge_out_of_range',
                        "表单「{$formName}」的明细表头合并区超出区段范围。",
                        null,
                    ));
                }
            }
        }

        return $result;
    }

    // ---------- 区块 ----------

    private function title(string $text, array $block): void
    {
        $row = $this->newRow();

        $row[0]['value'] = $text;
        $row[0]['style'] = [
            'bold' => true,
            'fontSize' => (int) ($block['fontSize'] ?? 18),
            'align' => 'center',
            'vAlign' => 'middle',
        ];

        $this->pushRow($row, (int) ($block['height'] ?? 42));
        $this->mergeAcross(count($this->cells) - 1, 0, $this->colCount - 1);
    }

    /**
     * 标签 + 值成对铺开。columns=2 表示一行放两对（四列）。
     *
     * @param  array<int, array>  $fields
     */
    private function pairs(array $fields, int $columns): void
    {
        $perRow = max(1, min($columns, intdiv($this->colCount, 2)));
        $chunks = array_chunk($fields, $perRow);

        foreach ($chunks as $chunk) {
            $row = $this->newRow();

            foreach ($chunk as $i => $field) {
                $labelCol = $i * 2;
                $valueCol = $labelCol + 1;

                if ($valueCol >= $this->colCount) {
                    break;
                }

                $row[$labelCol] = $this->labelCell((string) $field['label']);
                $row[$valueCol] = $this->valueCell($field);
            }

            $this->pushRow($row);

            // 最后一行不满时把末尾的值格拉通，否则右边会留一片孤立空格
            $used = count($chunk) * 2;

            if ($used > 0 && $used < $this->colCount) {
                $this->mergeAcross(count($this->cells) - 1, $used - 1, $this->colCount - 1);
            }
        }
    }

    /** 大段文字（备注之类）单独一行，标签在左，值横跨其余列 */
    private function footer(array $fields): void
    {
        foreach ($fields as $field) {
            $row = $this->newRow();

            $row[0] = $this->labelCell((string) $field['label']);
            $row[1] = $this->valueCell($field);
            $row[1]['style']['wrap'] = true;
            $row[1]['style']['vAlign'] = 'top';

            $tall = in_array((string) $field['type'], self::TALL_TYPES, true);

            $this->pushRow($row, $tall ? 56 : self::DEFAULT_ROW_HEIGHT);
            $this->mergeAcross(count($this->cells) - 1, 1, $this->colCount - 1);
        }
    }

    /** @param array<int, string> $labels */
    private function signatures(array $labels): void
    {
        $labels = array_values(array_filter(array_map('strval', $labels)));

        if ($labels === []) {
            return;
        }

        $row = $this->newRow();
        $slots = min(count($labels), $this->colCount);

        for ($i = 0; $i < $slots; $i++) {
            $row[$i]['value'] = $labels[$i].'：';
            $row[$i]['style'] = ['align' => 'left', 'vAlign' => 'bottom'];
        }

        $this->pushRow($row, 40);
    }

    private function blankRow(int $height): void
    {
        $this->pushRow($this->newRow(), $height);
    }

    /**
     * 不绑字段的固定文字。
     *
     * 告知卡下方的「报警电话：火警 119」、协议末尾的落款说明，这些内容在纸上
     * 是版式的一部分，不是某条记录的数据。以前没有这种积木，只能把它们硬塞进
     * 某个字段的标签里，既污染表单也印不对位置。
     */
    private function staticText(array $block): void
    {
        $row = $this->newRow();

        $row[0]['value'] = (string) ($block['text'] ?? '');
        $row[0]['style'] = array_filter([
            'bold' => (bool) ($block['bold'] ?? false),
            'fontSize' => isset($block['fontSize']) ? (int) $block['fontSize'] : null,
            'align' => (string) ($block['align'] ?? 'left'),
            'vAlign' => 'middle',
            'wrap' => true,
            'fill' => $block['fill'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== false);

        $this->pushRow($row, (int) ($block['height'] ?? self::DEFAULT_ROW_HEIGHT));
        $this->mergeAcross(count($this->cells) - 1, 0, $this->colCount - 1);
    }

    /**
     * 标签在上、值在下，按列铺开。
     *
     * 和 header_pairs 的区别只是方向，但这个方向决定了能不能装长文字：成对
     * 横排时值格只有半列宽，而告知卡的「危险危害因素」经常是两三百字，必须
     * 让它占满一整列的宽度、由行高去容纳。
     */
    private function columnFields(array $index, array $params, array $block, array &$notes, string $formName): void
    {
        $slots = array_values(array_filter((array) ($block['columns'] ?? []), 'is_array'));

        if ($slots === []) {
            return;
        }

        $span = max(1, intdiv($this->colCount, count($slots)));

        $headerRow = $this->newRow();
        $valueRow = $this->newRow();

        foreach ($slots as $i => $slot) {
            $col = $i * $span;

            if ($col >= $this->colCount) {
                break;
            }

            $label = (string) ($slot['label'] ?? '');
            $field = $this->resolveSlot($index, $params, $slot, $notes, $formName);

            $headerRow[$col] = $this->labelCell($label);
            $headerRow[$col]['style']['align'] = 'center';

            $valueRow[$col] = $field === null
                ? $this->emptyCell()
                : $this->valueCell($field);
            $valueRow[$col]['style']['wrap'] = true;
            $valueRow[$col]['style']['vAlign'] = 'top';
        }

        $headerIndex = count($this->cells);
        $this->pushRow($headerRow, (int) ($block['headerHeight'] ?? self::DEFAULT_ROW_HEIGHT));
        $this->pushRow($valueRow, (int) ($block['height'] ?? 80));

        // 每个槽位横跨 span 列；最后一个槽把剩下的列都吃掉，免得右边留空
        foreach ($slots as $i => $slot) {
            $from = $i * $span;
            $to = $i === count($slots) - 1 ? $this->colCount - 1 : $from + $span - 1;

            if ($from >= $this->colCount) {
                break;
            }

            $this->mergeAcross($headerIndex, $from, min($to, $this->colCount - 1));
            $this->mergeAcross($headerIndex + 1, $from, min($to, $this->colCount - 1));
        }
    }

    /**
     * 左列固定标签、右侧跨列长文。告知卡的「主要防范措施」「应急处置措施」就是这个形状。
     *
     * 标签写死在骨架里而不是取字段名：纸质告知卡上这几个字是法定叫法，
     * 表单字段叫「防范措施」还是「管控措施」不该影响印出来的抬头。
     */
    private function labelRows(array $index, array $params, array $block, array &$notes, string $formName): void
    {
        $labelCols = max(1, min((int) ($block['labelCols'] ?? 1), $this->colCount - 1));

        foreach ((array) ($block['rows'] ?? []) as $spec) {
            if (! is_array($spec)) {
                continue;
            }

            $label = (string) ($spec['label'] ?? '');
            $field = $this->resolveSlot($index, $params, $spec, $notes, $formName);
            $row = $this->newRow();

            $row[0] = $this->labelCell($label);
            $row[0]['style']['align'] = 'center';
            $row[$labelCols] = $field === null ? $this->emptyCell() : $this->valueCell($field);
            $row[$labelCols]['style']['wrap'] = true;
            $row[$labelCols]['style']['vAlign'] = 'top';

            $rowIndex = count($this->cells);
            $this->pushRow($row, (int) ($spec['height'] ?? 64));

            $this->mergeAcross($rowIndex, 0, $labelCols - 1);
            $this->mergeAcross($rowIndex, $labelCols, $this->colCount - 1);
        }
    }

    /**
     * 「危险源等级：□一级 □二级 □三级 □四级」这一行。
     *
     * 字段对得上就直接印值 —— 系统里有数据还让人用笔去勾是本末倒置；
     * 对不上才退回印空方框，那时这张纸的作用就是让人现场手填。
     */
    private function checkboxRow(array $index, array $params, array $block, array &$notes, string $formName): void
    {
        $options = array_values(array_filter(array_map('strval', (array) ($block['options'] ?? []))));
        $field = $this->resolveSlot($index, $params, $block, $notes, $formName);
        $row = $this->newRow();

        $row[0] = $this->labelCell((string) ($block['label'] ?? ''));

        if ($field !== null) {
            $row[1] = $this->valueCell($field);
        } else {
            $row[1]['value'] = implode('  ', array_map(static fn (string $o): string => '□'.$o, $options));
            $row[1]['style'] = ['align' => 'left', 'vAlign' => 'middle'];
        }

        $rowIndex = count($this->cells);
        $this->pushRow($row, (int) ($block['height'] ?? self::DEFAULT_ROW_HEIGHT));
        $this->mergeAcross($rowIndex, 1, $this->colCount - 1);
    }

    /**
     * 照纸质件逐格描出来的网格。
     *
     * 前面那些积木是「给模型选的形状」，这一块是「给人抄版式的尺子」：行高用毫米、
     * 每一格自己说横跨几列竖跨几行、字号颜色对齐都写死。告知牌那种左边三段文字框、
     * 中间一排安全标志、右边红蓝大字的排法，靠通用积木拼不出来，只能这样描。
     *
     * 格子按顺序填进没被上面竖向合并占掉的位置，所以骨架里不用写列号。
     * 一格只放一种东西：
     *  - text      静态文字，里面的 {{标签|备选标签}} 会按字段标签/编码解析成绑定占位；
     *  - slot/label 整格绑定一个字段（同其它积木的槽位）；
     *  - image     resources/experts/assets 下的图片，内联成 static_image；
     *  - checkbox  等级勾选行：字段对得上印值，对不上印空方框。
     */
    private function grid(array $index, array $params, array $block, array &$notes, string $formName): void
    {
        $hasSubform = $this->resolveSubform($index, null) !== null;
        // 「伤亡人员明细」这种给明细表打头的标题行：表单没有子表就连标题一起省掉
        $rows = array_values(array_filter(
            (array) ($block['rows'] ?? []),
            static fn ($row): bool => is_array($row) && ($hasSubform || ($row['ifSubform'] ?? false) !== true),
        ));

        if ($rows === []) {
            return;
        }

        $base = count($this->cells);
        $occupied = [];

        foreach ($rows as $spec) {
            $height = isset($spec['heightMm'])
                ? $this->mmToPx((float) $spec['heightMm'])
                : (int) ($spec['height'] ?? self::DEFAULT_ROW_HEIGHT);
            $this->pushRow($this->newRow(), max(1, $height));
        }

        foreach ($rows as $i => $spec) {
            $r = $base + $i;
            $c = 0;

            foreach (array_values(array_filter((array) ($spec['cells'] ?? []), 'is_array')) as $cellSpec) {
                while ($c < $this->colCount && ($occupied[$r][$c] ?? false)) {
                    $c++;
                }

                if ($c >= $this->colCount) {
                    $notes[] = $this->note('print.grid_overflow', "表单「{$formName}」的打印版式第 ".($i + 1).' 行格子多于列数，多出的已丢弃。');

                    break;
                }

                $colspan = max(1, min((int) ($cellSpec['colspan'] ?? 1), $this->colCount - $c));
                $rowspan = max(1, min((int) ($cellSpec['rowspan'] ?? 1), count($rows) - $i));
                $rowHeight = 0;

                for ($rr = $r; $rr < $r + $rowspan; $rr++) {
                    $rowHeight += $this->rowHeights[$rr];

                    for ($cc = $c; $cc < $c + $colspan; $cc++) {
                        $occupied[$rr][$cc] = true;
                    }
                }

                $this->cells[$r][$c] = $this->gridCell($index, $params, $cellSpec, $rowHeight, $notes, $formName);
                $this->mergeRect($r, $c, $r + $rowspan - 1, $c + $colspan - 1);
                $c += $colspan;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function gridCell(array $index, array $params, array $spec, int $rowHeight, array &$notes, string $formName): array
    {
        $style = $this->cellStyle($spec['style'] ?? []);

        if (isset($spec['image'])) {
            $cell = $this->imageCell((string) $spec['image'], $rowHeight, $notes, $formName);
        } elseif (isset($spec['checkbox']) && is_array($spec['checkbox'])) {
            $cell = $this->checkboxCell($index, $params, $spec['checkbox'], $notes, $formName);
        } elseif (isset($spec['slot']) || isset($spec['label'])) {
            $field = $this->resolveSlot($index, $params, $spec, $notes, $formName);

            if ($field !== null) {
                $cell = $this->valueCell($field);

                // 图片字段多张图的排法：row 横排 / column 竖排 / thumb 缩略图
                if (in_array($spec['imageLayout'] ?? null, ['row', 'column', 'thumb'], true)) {
                    $cell['binding']['imageConfig'] = ['layout' => $spec['imageLayout']];
                }
            } else {
                $cell = $this->emptyCell();
                $cell['value'] = (string) ($spec['fallback'] ?? '');
            }
        } else {
            $cell = $this->emptyCell();
            $cell['value'] = $this->resolveTextTokens($index, $params, (string) ($spec['text'] ?? ''));
        }

        $cell['style'] = array_replace($cell['style'], $style);

        return $cell;
    }

    /**
     * 「危险源等级：□一级 □二级 …」这种格。字段对得上印「前缀 + 值」，
     * 对不上就印空方框让人现场勾。
     *
     * @param  array<string, mixed>  $spec
     */
    private function checkboxCell(array $index, array $params, array $spec, array &$notes, string $formName): array
    {
        $prefix = (string) ($spec['prefix'] ?? '');
        $field = $this->resolveSlot($index, $params, $spec, $notes, $formName);
        $cell = $this->emptyCell();

        if ($field !== null) {
            $cell['value'] = $prefix.'{{'.$field['label'].'}}';

            return $cell;
        }

        $options = array_values(array_filter(array_map('strval', (array) ($spec['options'] ?? []))));
        $perLine = max(1, (int) ($spec['perLine'] ?? count($options)));
        $lines = array_map(
            static fn (array $chunk): string => implode('  ', array_map(static fn (string $o): string => '□'.$o, $chunk)),
            array_chunk($options, $perLine),
        );
        $cell['value'] = $prefix.implode("\n", $lines);

        return $cell;
    }

    /**
     * 静态文字里的 {{标签|备选标签}}：按顺序找第一个对得上的字段，换成它当前的标签
     * 占位（打印时被值替换）；一个都对不上就留空，让那一行变成「设备编号：」这样的
     * 手填空。也认 slotFieldKeys 里模型指定的映射（用 {{slot:xxx}} 引用）。
     */
    private function resolveTextTokens(array $index, array $params, string $text): string
    {
        if (! str_contains($text, '{{')) {
            return $text;
        }

        $map = is_array($params['slotFieldKeys'] ?? null) ? $params['slotFieldKeys'] : [];

        return (string) preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/u', function (array $m) use ($index, $map): string {
            foreach (explode('|', $m[1]) as $candidate) {
                $candidate = trim($candidate);

                if (str_starts_with($candidate, 'slot:')) {
                    $candidate = (string) ($map[substr($candidate, 5)] ?? '');
                }

                if ($candidate === '') {
                    continue;
                }

                // 页码、打印日期这类系统占位由打印预览按页解析，原样保留
                if (in_array($candidate, self::SYSTEM_TOKENS, true)) {
                    return '{{'.$candidate.'}}';
                }

                $field = $index['byCode'][$candidate] ?? $index['byLabel'][$candidate] ?? null;

                if ($field !== null
                    && ($field['parentId'] ?? null) === null
                    && FieldTypeVocabulary::isDataBearing((string) $field['type'])) {
                    return '{{'.$field['label'].'}}';
                }
            }

            return '';
        }, $text);
    }

    private function imageCell(string $asset, int $rowHeight, array &$notes, string $formName): array
    {
        $cell = $this->emptyCell();
        $dataUrl = self::assetDataUrl($asset);

        if ($dataUrl === null) {
            $notes[] = $this->note('print.asset_missing', "表单「{$formName}」的打印版式引用了不存在的图片 {$asset}，这一格留空。");

            return $cell;
        }

        $cell['binding'] = [
            'type' => 'static_image',
            'dataUrl' => $dataUrl,
            'fileName' => basename($asset),
            'imageConfig' => [
                'maxWidthPercent' => 100,
                'maxHeightPx' => max(20, $rowHeight),
                'objectFit' => 'contain',
                'objectPosition' => 'center',
            ],
        ];

        return $cell;
    }

    /**
     * resources/experts/assets 下的图片内联成 data URL。模板数据是自包含的 JSON，
     * 印的时候不该再回来找文件；同一次进程里反复用同一张图只读一次。
     */
    public static function assetDataUrl(string $asset): ?string
    {
        static $cache = [];

        $asset = trim(str_replace('\\', '/', $asset), '/');

        if ($asset === '' || str_contains($asset, '..') || preg_match('/^[a-z0-9_\/.-]+$/i', $asset) !== 1) {
            return null;
        }

        if (array_key_exists($asset, $cache)) {
            return $cache[$asset];
        }

        $path = resource_path('experts/assets/'.$asset);

        if (! is_file($path)) {
            return $cache[$asset] = null;
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'webp' => 'image/webp',
            default => 'image/png',
        };

        return $cache[$asset] = 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
    }

    /**
     * 只放行设计器认的样式键，别的丢掉；字号单位是 pt。
     *
     * @return array<string, mixed>
     */
    private function cellStyle(mixed $raw): array
    {
        $style = [];

        foreach (is_array($raw) ? $raw : [] as $key => $value) {
            $style[$key] = match ($key) {
                'bold', 'italic', 'underline', 'wrap' => (bool) $value,
                'fontSize', 'textIndent', 'borderWidth' => (int) $value,
                'fontFamily', 'color', 'fill', 'align', 'vAlign' => (string) $value,
                // 单格指定哪几条边画线；一排安全标志之间不该有竖线。
                // 也认简写："none" 一条都不画，"bottom" / "top,bottom" 只画指定的边
                'border' => match (true) {
                    is_array($value) => array_map(static fn ($side): bool => (bool) $side, array_intersect_key($value, array_flip(self::SIDES))),
                    is_string($value) => $this->borderShorthand($value),
                    default => null,
                },
                default => null,
            };
        }

        return array_filter($style, static fn ($v): bool => $v !== null);
    }

    private const SIDES = ['top', 'right', 'bottom', 'left'];

    /** @return array<string, bool> */
    private function borderShorthand(string $spec): array
    {
        $wanted = array_map('trim', explode(',', strtolower($spec)));
        $border = [];

        foreach (self::SIDES as $side) {
            $border[$side] = in_array('all', $wanted, true) || in_array($side, $wanted, true);
        }

        return $border;
    }

    /**
     * 页眉 / 页脚：三列（左、中、右）一行，和设计器「页眉页脚设置」存出来的结构一致。
     * 骨架写法：{ "left": "...", "center": "...", "right": "...", "excludeFirstPage": true, "fontSize": 9, "color": "#64748b" }
     * 文字里的 {{字段标签}} / {{当前页码}} 照静态文字的规则解析。
     *
     * @return array<string, mixed>|null
     */
    private function headerFooter(array $index, array $params, mixed $spec): ?array
    {
        if (! is_array($spec)) {
            return null;
        }

        $texts = [
            'left' => $this->resolveTextTokens($index, $params, (string) ($spec['left'] ?? '')),
            'center' => $this->resolveTextTokens($index, $params, (string) ($spec['center'] ?? '')),
            'right' => $this->resolveTextTokens($index, $params, (string) ($spec['right'] ?? '')),
        ];

        if (implode('', $texts) === '') {
            return null;
        }

        $base = $this->cellStyle($spec['style'] ?? []);
        $base += ['fontSize' => 9, 'color' => '#64748b', 'vAlign' => 'middle'];
        $cells = [];

        foreach ($texts as $side => $text) {
            $cell = $this->emptyCell();
            $cell['value'] = $text;
            $cell['style'] = $base + ['align' => $side];
            $cells[] = $cell;
        }

        return [
            'enabled' => true,
            'height' => max(8, (int) ($spec['heightMm'] ?? 15)),
            'cells' => [$cells],
            'rowHeights' => [32],
            'colWidths' => [1, 1, 1],
            'merges' => [],
            'excludeFirstPage' => (bool) ($spec['excludeFirstPage'] ?? false),
        ];
    }

    private function mmToPx(float|int|string $mm): int
    {
        return (int) round((float) $mm * 96 / 25.4);
    }

    private function applyBorders(): void
    {
        foreach ($this->cells as $r => $row) {
            foreach ($row as $c => $cell) {
                // 骨架里单独指定过边框的格子（例如一排标志之间不画竖线）不动
                if (isset($cell['style']['border'])) {
                    continue;
                }

                $this->cells[$r][$c]['style']['border'] = ['top' => true, 'right' => true, 'bottom' => true, 'left' => true];
                $this->cells[$r][$c]['style']['borderWidth'] = 1;
            }
        }
    }

    /**
     * 明细表格。主网格留占位行，真正的表头 + 数据样板行放进 subformRegions。
     */
    private function subformTable(array $index, array $params, array &$notes, string $formName, array $block = []): void
    {
        $subform = $this->resolveSubform($index, $params['subformFieldKey'] ?? null);

        if ($subform === null) {
            $notes[] = $this->note(
                'print.subform_missing',
                "表单「{$formName}」没有子表单字段，明细表格区块已跳过。",
            );

            return;
        }

        $columns = $this->pickSubformColumns($index, $subform, $params['subformColumnKeys'] ?? []);

        if ($columns === []) {
            $notes[] = $this->note(
                'print.subform_no_columns',
                "子表单「{$subform['label']}」没有可打印的列，明细表格区块已跳过。",
            );

            return;
        }

        $groups = $this->headerGroups($block, count($columns));
        $headerRows = $groups === [] ? 1 : 2;

        $anchorRow = count($this->cells);
        // 区段的行数 = 表头行 + 一行数据样板，打印时按实际行数展开
        for ($i = 0; $i < $headerRows + 1; $i++) {
            $this->blankRow(self::DEFAULT_ROW_HEIGHT);
        }

        $header = [];
        $template = [];

        foreach ($columns as $column) {
            $headerCell = $this->labelCell((string) $column['label']);
            $headerCell['style']['align'] = 'center';
            $header[] = $headerCell;

            $cell = $this->valueCell($column);
            // 子表列的绑定必须带 subformFieldId，否则渲染时会去主表找这个 code
            $cell['binding']['subformFieldId'] = (string) $subform['id'];
            $template[] = $cell;
        }

        [$cells, $merges] = $groups === []
            ? [[$header, $template], []]
            : $this->groupedHeader($groups, $header, $template);

        $this->subformRegions[] = [
            'id' => 'sf_gen_'.(++$this->regionSeq),
            'mode' => 'single',
            'displayDirection' => 'row',
            'showHeaders' => true,
            'tables' => [[
                'subformFieldId' => (string) $subform['id'],
                'subformFieldCode' => (string) $subform['code'],
                'subformLabel' => (string) $subform['label'],
                'isPrimary' => true,
            ]],
            'cells' => $cells,
            'rowHeights' => array_fill(0, count($cells), self::DEFAULT_ROW_HEIGHT),
            'colWidths' => $this->spreadWidths(count($columns)),
            'merges' => $merges,
            'anchorRow' => $anchorRow,
            'anchorCol' => 0,
            'spanRows' => count($cells),
            'spanCols' => count($columns),
            'dataRangeMode' => 'all',
            'pageBreakMode' => 'auto',
            'repeatHeaderOnNewPage' => true,
            'preventRowSplit' => true,
        ];

        // 报告里的明细表要和上下的表格一样顶到页边，而不是缩在左边一截
        if (($block['fillWidth'] ?? false) === true) {
            $this->subformRegions[array_key_last($this->subformRegions)]['fillPaperWidth'] = true;
        }
    }

    /**
     * 两级表头的分组定义，校验过跨度对得上列数。
     *
     * 对不上就整个放弃分组、退回单行表头：错位的表头比没有分组糟得多 ——
     * 「风险等级」印在「可能性 L」上面，看的人会照着错的列去填。
     *
     * @return array<int, array{label: string, span: int}>
     */
    private function headerGroups(array $block, int $columnCount): array
    {
        $groups = [];
        $total = 0;

        foreach ((array) ($block['headerGroups'] ?? []) as $group) {
            if (! is_array($group)) {
                return [];
            }

            $span = max(1, (int) ($group['span'] ?? 1));
            $groups[] = ['label' => (string) ($group['label'] ?? ''), 'span' => $span];
            $total += $span;
        }

        return $groups !== [] && $total === $columnCount ? $groups : [];
    }

    /**
     * 把单行表头改造成两行。
     *
     * label 为空的分组表示「这一列没有上级分类」，例如「序号」—— 它要从第一行
     * 纵向合并到第二行，而不是在上面顶一个空格子。
     *
     * @param  array<int, array{label: string, span: int}>  $groups
     * @param  array<int, array>  $header
     * @param  array<int, array>  $template
     * @return array{0: array<int, array<int, array>>, 1: array<int, array>}
     */
    private function groupedHeader(array $groups, array $header, array $template): array
    {
        $top = [];
        $bottom = $header;
        $merges = [];
        $col = 0;

        foreach ($groups as $group) {
            $label = $group['label'];
            $span = $group['span'];

            if ($label === '') {
                // 无分组的列：上下两行合成一格，文字留在上面那格
                for ($i = 0; $i < $span; $i++) {
                    $at = $col + $i;
                    $top[$at] = $header[$at];
                    $top[$at]['merge'] = ['rows' => 2, 'cols' => 1];
                    $bottom[$at] = $this->mergedChild(0, $at);
                    $merges[] = ['r1' => 0, 'c1' => $at, 'r2' => 1, 'c2' => $at];
                }

                $col += $span;

                continue;
            }

            $cell = $this->labelCell($label);
            $cell['style']['align'] = 'center';
            $top[$col] = $cell;

            if ($span > 1) {
                $merges[] = ['r1' => 0, 'c1' => $col, 'r2' => 0, 'c2' => $col + $span - 1];
                $top[$col]['merge'] = ['rows' => 1, 'cols' => $span];

                for ($i = 1; $i < $span; $i++) {
                    $top[$col + $i] = $this->mergedChild(0, $col);
                }
            }

            $col += $span;
        }

        ksort($top);

        return [[array_values($top), array_values($bottom), $template], $merges];
    }

    /** 被合并吃掉的格子。少写这个标记，预览会把右边的内容挤到最左边 */
    private function mergedChild(int $parentRow, int $parentCol): array
    {
        return [
            'value' => '',
            'style' => [],
            'merge' => ['parent' => $parentRow.':'.$parentCol],
            'binding' => null,
        ];
    }

    // ---------- 网格原语 ----------

    private function newRow(): array
    {
        return array_map(fn (): array => $this->emptyCell(), array_fill(0, $this->colCount, null));
    }

    private function pushRow(array $row, int $height = self::DEFAULT_ROW_HEIGHT): void
    {
        $this->cells[] = array_values($row);
        $this->rowHeights[] = $height;
    }

    private function emptyCell(): array
    {
        return ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];
    }

    private function labelCell(string $label): array
    {
        return [
            'value' => $label,
            'style' => ['bold' => true, 'fill' => self::LABEL_FILL, 'align' => 'left', 'vAlign' => 'middle'],
            'merge' => null,
            'binding' => null,
        ];
    }

    private function valueCell(array $field): array
    {
        return [
            // 设计器里值格显示的就是 {{标签}}，打印时被实际值替换
            'value' => '{{'.$field['label'].'}}',
            'style' => ['align' => 'left', 'vAlign' => 'middle'],
            'merge' => null,
            'binding' => [
                'type' => 'field',
                'fieldCode' => (string) $field['code'],
                'fieldLabel' => (string) $field['label'],
                'fieldType' => (string) $field['type'],
            ],
        ];
    }

    private function mergeAcross(int $row, int $from, int $to): void
    {
        $this->mergeRect($row, $from, $row, $to);
    }

    /**
     * 矩形合并。既登记 merges[] 区域，也给被吃掉的格子打 parent 标记 ——
     * 只写一边预览就会错位。
     *
     * 纵向能合并是两级表头的前提：「序号」那一列要从表头第一行一直占到第二行，
     * 而它旁边的「风险辨识」只占第一行、往右吃掉三列。
     */
    private function mergeRect(int $r1, int $c1, int $r2, int $c2): void
    {
        if ($r1 < 0 || $c1 < 0 || $r2 < $r1 || $c2 < $c1 || ($r1 === $r2 && $c1 === $c2)) {
            return;
        }

        $this->merges[] = ['r1' => $r1, 'c1' => $c1, 'r2' => $r2, 'c2' => $c2];
        $this->cells[$r1][$c1]['merge'] = ['rows' => $r2 - $r1 + 1, 'cols' => $c2 - $c1 + 1];

        for ($r = $r1; $r <= $r2; $r++) {
            for ($c = $c1; $c <= $c2; $c++) {
                if ($r === $r1 && $c === $c1) {
                    continue;
                }

                $this->cells[$r][$c] = $this->mergedChild($r1, $c1);
            }
        }
    }

    /**
     * 骨架里的一个槽位对应表单里的哪个字段。
     *
     * 先看模型填的 slotFieldKeys，再退回按槽位标签去匹配字段名。退路很重要：
     * 手写模板的标签用的就是行业里的法定叫法（「危险危害因素」「应急处置措施」），
     * 而字段基线也是照这些叫法写的，八成能直接对上 —— 不能因为模型漏填一个
     * 映射，就让这张卡上开天窗。
     *
     * @param  array<string, mixed>  $spec  带 slot / label 的骨架片段
     * @return array<string, mixed>|null
     */
    private function resolveSlot(array $index, array $params, array $spec, array &$notes, string $formName): ?array
    {
        $slot = (string) ($spec['slot'] ?? '');
        $label = (string) ($spec['label'] ?? '');
        $map = is_array($params['slotFieldKeys'] ?? null) ? $params['slotFieldKeys'] : [];
        // 骨架可以给几个别名：表单把「危险危害因素」叫成「危害因素」也该对上
        $aliases = array_values(array_filter((array) ($spec['aliases'] ?? []), 'is_string'));

        // 槽位名本身也当字段 code 试一次：照着表单基线写的骨架，槽位名就是字段 code
        foreach ([$map[$slot] ?? null, $label, $slot, ...$aliases] as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            $field = $index['byCode'][$key] ?? $index['byLabel'][$key] ?? null;

            if ($field !== null
                && ($field['parentId'] ?? null) === null
                && FieldTypeVocabulary::isDataBearing((string) $field['type'])) {
                return $field;
            }
        }

        if ($slot !== '') {
            $notes[] = $this->note(
                'print.slot_unmapped',
                "表单「{$formName}」的打印版式里「{$label}」没有对应的字段，这一格留空。",
            );
        }

        return null;
    }

    // ---------- 参数解析 ----------

    /**
     * @return array{byCode: array<string, array>, byLabel: array<string, array>, all: array<int, array>}
     */
    private function indexFields(array $fields): array
    {
        $byCode = [];
        $byLabel = [];

        foreach ($fields as $field) {
            $byCode[(string) ($field['code'] ?? '')] = $field;
            $byLabel[(string) ($field['label'] ?? '')] = $field;
        }

        return ['byCode' => $byCode, 'byLabel' => $byLabel, 'all' => $fields];
    }

    /**
     * 按 key 取字段，取不到就跳过并记一笔。模型偶尔会给标签而不是 code，所以两种都认。
     *
     * @param  bool  $fallback  一个都没对上时是否退化成表单前几个字段
     * @return array<int, array>
     */
    private function pickFields(array $index, mixed $keys, array &$notes, string $formName, bool $fallback = false): array
    {
        $picked = [];

        foreach (is_array($keys) ? $keys : [] as $key) {
            $key = (string) $key;
            $field = $index['byCode'][$key] ?? $index['byLabel'][$key] ?? null;

            if ($field === null) {
                $notes[] = $this->note(
                    'print.field_missing',
                    "表单「{$formName}」的打印模板引用了不存在的字段 {$key}，已跳过。",
                );

                continue;
            }

            // 子表字段只能出现在明细区段里，放主网格打印出来是空的
            if (($field['parentId'] ?? null) !== null) {
                continue;
            }

            if (! FieldTypeVocabulary::isDataBearing((string) $field['type'])) {
                continue;
            }

            $picked[] = $field;
        }

        if ($picked !== [] || ! $fallback) {
            return $picked;
        }

        // 一个都没对上就退化成表单前几个可录入字段，至少模板不是空的
        foreach ($index['all'] as $field) {
            if (($field['parentId'] ?? null) !== null || ! FieldTypeVocabulary::isDataBearing((string) $field['type'])) {
                continue;
            }

            $picked[] = $field;

            if (count($picked) >= 6) {
                break;
            }
        }

        return $picked;
    }

    private function resolveSubform(array $index, mixed $preferredKey): ?array
    {
        $key = is_string($preferredKey) ? $preferredKey : '';
        $candidate = $index['byCode'][$key] ?? $index['byLabel'][$key] ?? null;

        if ($candidate !== null && (string) $candidate['type'] === 'subform') {
            return $candidate;
        }

        foreach ($index['all'] as $field) {
            if ((string) ($field['type'] ?? '') === 'subform') {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return array<int, array>
     */
    private function pickSubformColumns(array $index, array $subform, mixed $keys): array
    {
        $children = [];

        foreach ($index['all'] as $field) {
            if (($field['parentId'] ?? null) === ($subform['id'] ?? null)
                && FieldTypeVocabulary::isDataBearing((string) ($field['type'] ?? ''))) {
                $children[(string) $field['code']] = $field;
            }
        }

        $picked = [];

        foreach (is_array($keys) ? $keys : [] as $key) {
            $key = (string) $key;

            foreach ($children as $code => $child) {
                if ($code === $key || (string) $child['label'] === $key) {
                    $picked[] = $child;

                    break;
                }
            }
        }

        // 一列都没对上就全列打印；超过 8 列纸上挤不下，截断
        return array_slice($picked !== [] ? $picked : array_values($children), 0, 8);
    }

    /** @return array<int, int> */
    private function normalizeColWidths(mixed $raw): array
    {
        $widths = [];

        foreach (is_array($raw) ? $raw : [] as $width) {
            if (is_numeric($width) && (int) $width > 0) {
                $widths[] = (int) $width;
            }
        }

        // 至少两列（标签 + 值），否则成对铺开无处落脚
        return count($widths) >= 2 ? $widths : [90, 150, 90, 150];
    }

    /** @return array<int, int> */
    private function spreadWidths(int $count): array
    {
        $total = array_sum($this->normalizeColWidths([]));

        return array_fill(0, max(1, $count), max(60, intdiv($total, max(1, $count))));
    }

    private function printOptions(array $overrides): array
    {
        return array_replace([
            'backgroundEnabled' => false,
            'watermarkEnabled' => false,
            'watermarkText' => '',
            'watermarkOpacity' => 20,
            'watermarkAngle' => -30,
            'heightMode' => 'dynamic',
            'repeatHeader' => true,
            'printPurpose' => 'document',
        ], $overrides);
    }

    private function paper(array $overrides): array
    {
        return array_replace([
            'type' => 'A4',
            'orientation' => 'portrait',
            // 毫米，跟设计器的默认页边距一致
            'margins' => ['top' => 19.1, 'bottom' => 19.1, 'left' => 17.8, 'right' => 17.8],
            'zoom' => 1,
        ], $overrides);
    }

    private function note(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}

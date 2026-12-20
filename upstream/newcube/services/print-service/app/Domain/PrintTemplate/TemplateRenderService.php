<?php

namespace App\Domain\PrintTemplate;

/**
 * 打印模板数据合并引擎：将模板 JSON + 表单实例数据合并，输出完整 HTML。
 *
 * 支持：
 * - 字段绑定值替换（root_values）
 * - 子表单行展开（subform_values）
 * - 系统字段注入（print_date、page_number 等）
 * - 图片字段 <img> 渲染
 * - 数字格式化
 * - 合并单元格处理
 */
class TemplateRenderService
{
    private array $fieldMap = [];

    /**
     * @param  array  $templateData  模板 JSON（cells, rowHeights, colWidths, merges, paper, printOptions 等）
     * @param  array  $instanceData  表单实例数据 ['root_values' => [...], 'subform_values' => [...]]
     * @return string 完整的 HTML 页面
     */
    private array $memberNameMap = [];

    private array $deptNameMap = [];

    public function render(array $templateData, array $instanceData = [], array $fieldDefinitions = []): string
    {
        $this->fieldMap = $this->buildFieldDefMap($fieldDefinitions);
        \App\Support\Jdy2PrintLimits::assertTemplateAndInstance($templateData, $instanceData); // jdy2-audit: Z-086 render limits
        $cells = $templateData['cells'] ?? [];
        $rowHeights = $templateData['rowHeights'] ?? [];
        $colWidths = $templateData['colWidths'] ?? [];
        $merges = $this->normalizeMerges($templateData['merges'] ?? []);
        $paper = $templateData['paper'] ?? ['type' => 'A4', 'orientation' => 'portrait', 'margins' => ['top' => 19.1, 'bottom' => 19.1, 'left' => 17.8, 'right' => 17.8]];
        $printOptions = $templateData['printOptions'] ?? [];
        $subformRegions = $templateData['subformRegions'] ?? [];

        $rootValues = $instanceData['root_values'] ?? [];
        $subformValues = $instanceData['subform_values'] ?? [];

        $expanded = $this->expandSubformRows($cells, $rowHeights, $colWidths, $merges, $subformRegions, $subformValues);
        $finalCells = $expanded['cells'];
        $finalRowHeights = $expanded['rowHeights'];
        $colWidths = $expanded['colWidths'];
        $merges = $expanded['merges'];

        $mergeMap = $this->buildMergeMap($merges);

        $html = $this->buildPageCSS($paper, $printOptions);
        $html .= '<div class="print-page">';

        if (! empty($printOptions['watermarkEnabled']) && ! empty($printOptions['watermarkText'])) {
            $html .= $this->renderWatermark($printOptions);
        }

        $html .= '<table class="print-table" cellspacing="0" cellpadding="0">';

        $firstSubformHeaderSeen = false;
        foreach ($finalCells as $r => $row) {
            if (! is_array($row)) {
                continue;
            }

            $isHeaderRow = false;
            foreach ($row as $cell) {
                if (! empty($cell['style']['isSubformHeader'])) {
                    $isHeaderRow = true;
                    break;
                }
            }
            $trStyle = '';
            if ($isHeaderRow) {
                if ($firstSubformHeaderSeen) {
                    $trStyle = ' style="page-break-before: always;"';
                } else {
                    $firstSubformHeaderSeen = true;
                }
            }
            $html .= "<tr{$trStyle}>";
            foreach ($row as $c => $cell) {
                if (! is_array($cell)) {
                    continue;
                }
                $key = "$r:$c";

                if (isset($mergeMap['children'][$key])) {
                    continue;
                }

                $rowspan = 1;
                $colspan = 1;
                if (isset($mergeMap['anchors'][$key])) {
                    $anchor = $mergeMap['anchors'][$key];
                    $rowspan = $anchor['r2'] - $anchor['r1'] + 1;
                    $colspan = $anchor['c2'] - $anchor['c1'] + 1;
                }

                $value = $this->resolveCellValue($cell, $rootValues);
                $style = $this->buildCellCSS($cell['style'] ?? [], $colWidths[$c] ?? 80, $finalRowHeights[$r] ?? 24, $printOptions);
                $borderStyle = $this->buildBorderCSS($cell['style'] ?? []);

                $attrs = '';
                if ($rowspan > 1) {
                    $attrs .= " rowspan=\"$rowspan\"";
                }
                if ($colspan > 1) {
                    $attrs .= " colspan=\"$colspan\"";
                }

                $html .= "<td{$attrs} style=\"{$style}{$borderStyle}\">{$value}</td>";
            }
            $html .= '</tr>';
        }

        $html .= '</table></div>';

        return $this->wrapFullHTML($html, $paper);
    }

    private function resolveCellValue(array $cell, array $rootValues): string
    {
        $binding = $cell['binding'] ?? null;

        if ($binding) {
            $type = $binding['type'] ?? '';

            if ($type === 'field') {
                $code = $binding['fieldCode'] ?? '';
                $label = $binding['fieldLabel'] ?? '';
                if (isset($rootValues[$code])) {
                    $val = $rootValues[$code];
                    $fieldDef = $this->fieldMap[$code] ?? null;
                    $fieldType = $fieldDef['type'] ?? ($binding['fieldType'] ?? '');
                    $settings = $fieldDef['specialSettings'] ?? [];

                    if ($this->shouldRenderAsImage($fieldType, $code, $label, $val)) {
                        $imgUrl = $this->resolveImageUrl($val);
                        if ($imgUrl) {
                            return $this->renderImageTag($imgUrl, $binding['imageConfig'] ?? []);
                        }
                    }

                    if ($fieldType === 'rich_text' && is_string($val)) {
                        return nl2br($this->escape($val));
                    }

                    if ($fieldType === 'textarea' && is_string($val)) {
                        return nl2br(htmlspecialchars($val));
                    }

                    if ($fieldType && $fieldDef) {
                        $formatted = $this->formatByFieldType($fieldType, $val, $settings);
                        if ($formatted !== null) {
                            return htmlspecialchars($formatted);
                        }
                    }

                    return htmlspecialchars($this->formatValue($val));
                }

                return '{{'.htmlspecialchars($label ?: $code).'}}';
            }

            if ($type === 'system') {
                return htmlspecialchars($this->systemFieldValue($binding['systemKey'] ?? ''));
            }

            if ($type === 'formula') {
                return '[='.htmlspecialchars($binding['expression'] ?? '').']';
            }

            if ($type === 'qrcode') {
                $label = $binding['label'] ?? '[二维码]';
                $size = $binding['size'] ?? 128;

                return '<div style="width:'.(int) $size.'px;height:'.(int) $size.'px;border:1px solid #ccc;display:flex;align-items:center;justify-content:center;font-size:10px;color:#999;">'.htmlspecialchars($label).'</div>';
            }
        }

        return htmlspecialchars($cell['value'] ?? '');
    }

    private function formatValue(mixed $val): string
    {
        if (is_null($val)) {
            return '';
        }
        if (is_array($val)) {
            return implode(', ', array_map(fn ($v) => $this->formatValue($v), $val));
        }
        if (is_bool($val)) {
            return $val ? '是' : '否';
        }

        return (string) $val;
    }

    private function isImageField(string $code, string $label = ''): bool
    {
        return str_contains($code, 'image') || str_contains($code, 'photo') || str_contains($code, 'attachment')
            || str_contains($code, 'picture') || str_contains($code, 'signature') || str_contains($code, 'sign')
            || mb_strpos($label, '签字') !== false || mb_strpos($label, '签名') !== false;
    }

    private function looksLikeSignatureValue(mixed $val): bool
    {
        return is_array($val) && isset($val['url']) && isset($val['signedAt']);
    }

    private function resolveImageUrl(mixed $val): ?string
    {
        $url = is_string($val) ? $val : (is_array($val) && is_string($val['url'] ?? null) ? $val['url'] : null);
        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowlist = array_map(
            static fn (mixed $item): string => strtolower(trim((string) $item)),
            (array) config('services.print.image_host_allowlist', [])
        );

        return in_array($scheme, ['http', 'https'], true) && $host !== '' && in_array($host, $allowlist, true)
            ? $url
            : null;
    }

    private function systemFieldValue(string $key): string
    {
        return match ($key) {
            'print_date' => date('Y-m-d'),
            'created_by' => '(填写人)',
            'created_at' => '(填写时间)',
            'updated_at' => '(修改时间)',
            'serial_number' => '(流水号)',
            'page_number' => '1',
            'total_pages' => '1',
            default => '{{'.$key.'}}',
        };
    }

    private const ALLOWED_FONT_FAMILIES = [
        '黑体', '宋体', '微软雅黑', '楷体', '仿宋',
        'SimHei', 'SimSun', 'Microsoft YaHei', 'KaiTi', 'FangSong',
        'Arial', 'Helvetica', 'Times New Roman', 'Courier New', 'Verdana',
        'sans-serif', 'serif', 'monospace',
    ];

    private const ALLOWED_ALIGNS = ['left', 'center', 'right', 'justify'];

    private const ALLOWED_VALIGNS = ['top', 'middle', 'bottom'];

    private function sanitizeColor(string $value): ?string
    {
        $v = trim($value);
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $v)) {
            return $v;
        }
        if (preg_match('/^rgb\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*\)$/i', $v)) {
            return $v;
        }
        if (preg_match('/^rgba\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*[\d.]+\s*\)$/i', $v)) {
            return $v;
        }
        $named = ['black', 'white', 'red', 'green', 'blue', 'yellow', 'orange', 'purple', 'gray', 'grey', 'pink', 'brown', 'cyan', 'magenta', 'transparent'];
        if (in_array(strtolower($v), $named, true)) {
            return $v;
        }

        return null;
    }

    private function sanitizeFontFamily(string $value): ?string
    {
        $v = trim($value);
        foreach (self::ALLOWED_FONT_FAMILIES as $font) {
            if (strcasecmp($v, $font) === 0) {
                return $font;
            }
        }

        return null;
    }

    private function buildCellCSS(array $style, int $width, int $height, array $printOptions): string
    {
        $css = "min-width:{$width}px;";

        $isDynamic = ($printOptions['heightMode'] ?? 'dynamic') === 'dynamic';
        if ($isDynamic) {
            $css .= "min-height:{$height}px;height:auto;";
        } else {
            $css .= "height:{$height}px;overflow:hidden;";
        }

        if (! empty($style['fontFamily'])) {
            $safeFont = $this->sanitizeFontFamily($style['fontFamily']);
            if ($safeFont) {
                $css .= "font-family:{$safeFont};";
            }
        }
        if (! empty($style['fontSize']) && is_numeric($style['fontSize'])) {
            $size = max(1, min(200, (int) $style['fontSize']));
            $css .= "font-size:{$size}pt;";
        }
        if (! empty($style['bold'])) {
            $css .= 'font-weight:bold;';
        }
        if (! empty($style['italic'])) {
            $css .= 'font-style:italic;';
        }
        if (! empty($style['underline'])) {
            $css .= 'text-decoration:underline;';
        }
        if (! empty($style['color'])) {
            $safeColor = $this->sanitizeColor($style['color']);
            if ($safeColor) {
                $css .= "color:{$safeColor};";
            }
        }
        if (! empty($style['fill'])) {
            $safeFill = $this->sanitizeColor($style['fill']);
            if ($safeFill) {
                $css .= "background-color:{$safeFill};";
            }
        }
        if (! empty($style['align']) && in_array($style['align'], self::ALLOWED_ALIGNS, true)) {
            $css .= "text-align:{$style['align']};";
        }
        if (! empty($style['vAlign']) && in_array($style['vAlign'], self::ALLOWED_VALIGNS, true)) {
            $css .= "vertical-align:{$style['vAlign']};";
        }
        // 与 Studio 预览对齐：打印一律换行，禁止省略号截断
        $css .= 'white-space:pre-wrap;word-break:break-word;overflow-wrap:anywhere;';
        if (! empty($style['preventRowSplit'])) {
            $css .= 'page-break-inside:avoid;';
        }

        return $css;
    }

    private function buildBorderCSS(array $style): string
    {
        $border = $style['border'] ?? null;
        if (! $border) {
            return '';
        }

        $w = max(0, min(20, (int) ($style['borderWidth'] ?? 1))).'px';
        $css = '';
        if (! empty($border['top'])) {
            $css .= "border-top:{$w} solid #000;";
        }
        if (! empty($border['right'])) {
            $css .= "border-right:{$w} solid #000;";
        }
        if (! empty($border['bottom'])) {
            $css .= "border-bottom:{$w} solid #000;";
        }
        if (! empty($border['left'])) {
            $css .= "border-left:{$w} solid #000;";
        }

        return $css;
    }

    /**
     * Normalize merge descriptors to r1/c1/r2/c2.
     * Studio/current: {r1,c1,r2,c2}; legacy seed/Mongo: {row,col,rowspan,colspan}.
     *
     * @param  array<int, mixed>  $merges
     * @return list<array{r1:int,c1:int,r2:int,c2:int}>
     */
    private function normalizeMerges(array $merges): array
    {
        $out = [];
        foreach ($merges as $m) {
            if (! is_array($m)) {
                continue;
            }
            if (isset($m['r1'], $m['c1'], $m['r2'], $m['c2'])) {
                $out[] = [
                    'r1' => (int) $m['r1'],
                    'c1' => (int) $m['c1'],
                    'r2' => (int) $m['r2'],
                    'c2' => (int) $m['c2'],
                ];

                continue;
            }
            if (isset($m['row'], $m['col'])) {
                $r1 = (int) $m['row'];
                $c1 = (int) $m['col'];
                $rs = max(1, (int) ($m['rowspan'] ?? 1));
                $cs = max(1, (int) ($m['colspan'] ?? 1));
                $out[] = [
                    'r1' => $r1,
                    'c1' => $c1,
                    'r2' => $r1 + $rs - 1,
                    'c2' => $c1 + $cs - 1,
                ];
            }
        }

        return $out;
    }

    private function buildMergeMap(array $merges): array
    {
        $anchors = [];
        $children = [];

        foreach ($this->normalizeMerges($merges) as $m) {
            \App\Support\Jdy2PrintLimits::assertMergeSpan($m); // jdy2-audit: Z-086 merge span
            $anchors["{$m['r1']}:{$m['c1']}"] = $m;
            for ($r = $m['r1']; $r <= $m['r2']; $r++) {
                for ($c = $m['c1']; $c <= $m['c2']; $c++) {
                    if ($r !== $m['r1'] || $c !== $m['c1']) {
                        $children["$r:$c"] = true;
                    }
                }
            }
        }

        return ['anchors' => $anchors, 'children' => $children];
    }

    private function expandSubformRows(array $cells, array $rowHeights, array $colWidths, array $merges, array $regions, array $subformValues): array
    {
        if (empty($regions)) {
            return ['cells' => $cells, 'rowHeights' => $rowHeights, 'colWidths' => $colWidths, 'merges' => $merges];
        }

        usort($regions, fn ($a, $b) => ($b['anchorRow'] ?? $b['dataRowRange']['start'] ?? 0) - ($a['anchorRow'] ?? $a['dataRowRange']['start'] ?? 0));

        $emptyCell = ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];

        foreach ($regions as $region) {
            $isV2 = isset($region['id']) && isset($region['tables']);

            if ($isV2) {
                if (empty($region['cells']) || empty($region['tables'])) {
                    continue;
                }

                $records = $this->joinRecords($region, $subformValues);

                $anchorR = $region['anchorRow'];
                $anchorC = $region['anchorCol'];
                $tplCells = $region['cells'] ?? [];
                $tplRowHeights = $region['rowHeights'] ?? [];
                $tplColWidths = $region['colWidths'] ?? [];
                $tplRowCount = count($tplCells);
                $tplColCount = count($tplCells[0] ?? []);
                $direction = $region['displayDirection'] ?? 'row';
                $showHeaders = $region['showHeaders'] ?? false;
                $spanRows = $region['spanRows'] ?? $tplRowCount;
                $spanCols = $region['spanCols'] ?? $tplColCount;

                if ($tplColCount === 0 || $tplRowCount === 0) {
                    continue;
                }

                $totalCols = count($cells[0] ?? []);

                if ($direction === 'row') {
                    $dataStartRow = $showHeaders ? 1 : 0;
                    $tplDataRow = min($dataStartRow, $tplRowCount - 1);

                    // dataRangeMode limit
                    if (($region['dataRangeMode'] ?? 'all') === 'limit' && ($region['dataRangeLimit'] ?? 0) > 0) {
                        $records = array_slice($records, 0, $region['dataRangeLimit']);
                    }

                    // pageBreakMode maxPerPage
                    $chunkSize = ($region['pageBreakMode'] ?? 'auto') === 'maxPerPage' && ($region['maxPerPage'] ?? 0) > 0
                        ? (int) $region['maxPerPage']
                        : max(count($records), 1);

                    $expandedRows = [];
                    $expandedHeights = [];
                    $localHeaderOffsets = [];

                    $pushHeader = function () use (&$expandedRows, &$expandedHeights, &$localHeaderOffsets, $totalCols, $anchorC, $tplColCount, $tplCells, $tplRowHeights) {
                        $localHeaderOffsets[] = count($expandedRows);
                        $headerRow = [];
                        for ($c = 0; $c < $totalCols; $c++) {
                            if ($c >= $anchorC && $c < $anchorC + $tplColCount) {
                                $tc = $c - $anchorC;
                                $tplCell = $tplCells[0][$tc] ?? null;
                                $label = $tplCell['value'] ?? '';
                                if (! $label && $tplCell && isset($tplCell['binding']['type']) && $tplCell['binding']['type'] === 'field') {
                                    $label = $tplCell['binding']['fieldLabel'] ?? '';
                                }
                                $headerRow[] = ['value' => $label, 'style' => ['bold' => true, 'fill' => '#f5f5f5', 'border' => ['top' => true, 'right' => true, 'bottom' => true, 'left' => true]], 'merge' => null, 'binding' => null];
                            } else {
                                $headerRow[] = ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];
                            }
                        }
                        $expandedRows[] = $headerRow;
                        $expandedHeights[] = $tplRowHeights[0] ?? 24;
                    };

                    if (empty($records)) {
                        if ($showHeaders) {
                            $pushHeader();
                        }
                        // 空态占位行
                        $emptyRow = [];
                        for ($c = 0; $c < $totalCols; $c++) {
                            if ($c >= $anchorC && $c < $anchorC + $tplColCount) {
                                $emptyRow[] = ['value' => '暂无明细', 'style' => ['color' => '#999', 'align' => 'center', 'fill' => '#fafafa', 'border' => ['top' => true, 'right' => true, 'bottom' => true, 'left' => true]], 'merge' => null, 'binding' => null];
                            } else {
                                $emptyRow[] = ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];
                            }
                        }
                        $expandedRows[] = $emptyRow;
                        $expandedHeights[] = $tplRowHeights[$tplDataRow] ?? 24;
                    } else {
                        for ($start = 0; $start < count($records); $start += $chunkSize) {
                            $chunk = array_slice($records, $start, $chunkSize);
                            if ($showHeaders) {
                                $pushHeader();
                            }
                            foreach ($chunk as $record) {
                                $fullRow = [];
                                for ($c = 0; $c < $totalCols; $c++) {
                                    if ($c >= $anchorC && $c < $anchorC + $tplColCount) {
                                        $tc = $c - $anchorC;
                                        $tplCell = $tplCells[$tplDataRow][$tc] ?? null;
                                        $cell = $tplCell ? array_merge(['value' => '', 'style' => [], 'merge' => null, 'binding' => null], $tplCell) : ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];
                                        if (isset($cell['binding']['type'])) {
                                            if ($cell['binding']['type'] === 'field') {
                                                $fieldCode = $cell['binding']['fieldCode'] ?? '';
                                                $cell['value'] = ($record && isset($record[$fieldCode])) ? $this->formatSubformValue($fieldCode, $record[$fieldCode]) : '';
                                                $cell['binding'] = null;
                                            } elseif ($cell['binding']['type'] === 'qrcode') {
                                                $b = $cell['binding'];
                                                $qrText = '[二维码]';
                                                if (($b['qrMode'] ?? '') === 'entry') {
                                                    $qrText = $b['label'] ?? '[入口码]';
                                                } elseif (($b['qrMode'] ?? '') === 'field' && ! empty($b['fieldCode'])) {
                                                    $raw = $record[$b['fieldCode']] ?? null;
                                                    $qrText = ($raw !== null && $raw !== '') ? (string) $raw : '{{'.($b['fieldLabel'] ?? $b['fieldCode']).'}}';
                                                }
                                                $cell['value'] = '';
                                                $cell['binding'] = ['type' => 'qrcode', 'qrMode' => 'entry', 'label' => $qrText, 'size' => $b['size'] ?? 128];
                                            }
                                        }
                                        $cell['merge'] = null;
                                        if (! empty($region['preventRowSplit'])) {
                                            $cell['style']['preventRowSplit'] = true;
                                        }
                                        $fullRow[] = $cell;
                                    } else {
                                        $fullRow[] = ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];
                                    }
                                }
                                $expandedRows[] = $fullRow;
                                $expandedHeights[] = $tplRowHeights[$tplDataRow] ?? 24;
                            }
                        }
                    }

                    array_splice($cells, $anchorR, $spanRows, $expandedRows);
                    array_splice($rowHeights, $anchorR, $spanRows, $expandedHeights);

                    $rowDelta = count($expandedRows) - $spanRows;
                    $merges = array_values(array_filter($merges, function ($m) use ($anchorR, $spanRows) {
                        return ! (($m['r1'] ?? 0) >= $anchorR && ($m['r2'] ?? 0) < $anchorR + $spanRows);
                    }));
                    $merges = array_map(function ($m) use ($anchorR, $spanRows, $rowDelta) {
                        if (($m['r1'] ?? 0) >= $anchorR + $spanRows) {
                            $m['r1'] = ($m['r1'] ?? 0) + $rowDelta;
                            $m['r2'] = ($m['r2'] ?? 0) + $rowDelta;
                        }

                        return $m;
                    }, $merges);

                    // 标记表头行（用于 repeatHeaderOnNewPage）
                    if (($region['repeatHeaderOnNewPage'] ?? true) !== false && ! empty($localHeaderOffsets)) {
                        foreach ($localHeaderOffsets as $off) {
                            $globalRow = $anchorR + $off;
                            if (isset($cells[$globalRow])) {
                                foreach ($cells[$globalRow] as &$cell) {
                                    $cell['style']['isSubformHeader'] = true;
                                }
                                unset($cell);
                            }
                        }
                    }
                } else {
                    $dataStartCol = $showHeaders ? 1 : 0;
                    $tplDataCol = min($dataStartCol, $tplColCount - 1);

                    // dataRangeMode limit
                    if (($region['dataRangeMode'] ?? 'all') === 'limit' && ($region['dataRangeLimit'] ?? 0) > 0) {
                        $records = array_slice($records, 0, $region['dataRangeLimit']);
                    }

                    $recordCount = count($records);
                    $effectiveRecordCount = max($recordCount, 1);
                    $totalNewCols = $effectiveRecordCount + ($showHeaders ? 1 : 0);
                    $colDelta = $totalNewCols - $spanCols;

                    $expandedColWidths = [];
                    if ($showHeaders) {
                        $expandedColWidths[] = $tplColWidths[0] ?? 80;
                    }
                    for ($recIdx = 0; $recIdx < $effectiveRecordCount; $recIdx++) {
                        $expandedColWidths[] = $tplColWidths[$tplDataCol] ?? 80;
                    }
                    array_splice($colWidths, $anchorC, $spanCols, $expandedColWidths);

                    $totalRows = count($cells);
                    for ($r = 0; $r < $totalRows; $r++) {
                        if ($r >= $anchorR && $r < $anchorR + $tplRowCount) {
                            $tplRi = $r - $anchorR;
                            $newCols = [];

                            if ($showHeaders) {
                                $tplCell = $tplCells[$tplRi][0] ?? $emptyCell;
                                $label = $tplCell['value'] ?? '';
                                if (! $label && isset($tplCell['binding']['type']) && $tplCell['binding']['type'] === 'field') {
                                    $label = $tplCell['binding']['fieldLabel'] ?? '';
                                }
                                $newCols[] = ['value' => $label, 'style' => ['bold' => true, 'fill' => '#f5f5f5', 'border' => ['top' => true, 'right' => true, 'bottom' => true, 'left' => true]], 'merge' => null, 'binding' => null];
                            }

                            if ($recordCount === 0) {
                                $isHeaderRow = $showHeaders && $tplRi === 0;
                                $newCols[] = ['value' => '暂无明细', 'style' => ['color' => '#999', 'align' => 'center', 'fill' => '#fafafa', 'border' => ['top' => true, 'right' => true, 'bottom' => true, 'left' => true], 'bold' => $isHeaderRow], 'merge' => null, 'binding' => null];
                            } else {
                                for ($recIdx = 0; $recIdx < $recordCount; $recIdx++) {
                                    $record = $records[$recIdx] ?? null;
                                    $tplCell = $tplCells[$tplRi][$tplDataCol] ?? $emptyCell;
                                    $cell = $tplCell ? array_merge(['value' => '', 'style' => [], 'merge' => null, 'binding' => null], $tplCell) : ['value' => '', 'style' => [], 'merge' => null, 'binding' => null];
                                    if (isset($cell['binding']['type'])) {
                                        if ($cell['binding']['type'] === 'field') {
                                            $fieldCode = $cell['binding']['fieldCode'] ?? '';
                                            $cell['value'] = ($record && isset($record[$fieldCode])) ? $this->formatSubformValue($fieldCode, $record[$fieldCode]) : '';
                                            $cell['binding'] = null;
                                        } elseif ($cell['binding']['type'] === 'qrcode') {
                                            $b = $cell['binding'];
                                            $qrText = '[二维码]';
                                            if (($b['qrMode'] ?? '') === 'entry') {
                                                $qrText = $b['label'] ?? '[入口码]';
                                            } elseif (($b['qrMode'] ?? '') === 'field' && ! empty($b['fieldCode'])) {
                                                $raw = $record[$b['fieldCode']] ?? null;
                                                $qrText = ($raw !== null && $raw !== '') ? (string) $raw : '{{'.($b['fieldLabel'] ?? $b['fieldCode']).'}}';
                                            }
                                            $cell['value'] = '';
                                            $cell['binding'] = ['type' => 'qrcode', 'qrMode' => 'entry', 'label' => $qrText, 'size' => $b['size'] ?? 128];
                                        }
                                    }
                                    $cell['merge'] = null;
                                    if (! empty($region['preventRowSplit'])) {
                                        $cell['style']['preventRowSplit'] = true;
                                    }
                                    $newCols[] = $cell;
                                }
                            }

                            array_splice($cells[$r], $anchorC, $spanCols, $newCols);
                        } else {
                            if ($colDelta > 0) {
                                $fillers = array_fill(0, $colDelta, $emptyCell);
                                array_splice($cells[$r], $anchorC + $spanCols, 0, $fillers);
                            } elseif ($colDelta < 0) {
                                array_splice($cells[$r], $anchorC + $totalNewCols, -$colDelta);
                            }
                        }
                    }

                    $merges = array_values(array_filter($merges, function ($m) use ($anchorC, $spanCols, $anchorR, $tplRowCount) {
                        return ! (
                            ($m['c1'] ?? 0) >= $anchorC && ($m['c2'] ?? 0) < $anchorC + $spanCols
                            && ($m['r1'] ?? 0) >= $anchorR && ($m['r2'] ?? 0) < $anchorR + $tplRowCount
                        );
                    }));
                    $merges = array_map(function ($m) use ($anchorC, $spanCols, $colDelta) {
                        if (($m['c1'] ?? 0) >= $anchorC + $spanCols) {
                            $m['c1'] = ($m['c1'] ?? 0) + $colDelta;
                            $m['c2'] = ($m['c2'] ?? 0) + $colDelta;
                        }

                        return $m;
                    }, $merges);
                }
            } else {
                $code = $region['subformFieldCode'] ?? '';
                $dataRows = $subformValues[$code] ?? [];
                if (empty($dataRows)) {
                    continue;
                }

                $start = $region['dataRowRange']['start'] ?? 0;
                $end = $region['dataRowRange']['end'] ?? 0;
                $templateRows = array_slice($cells, $start, $end - $start + 1);
                $templateHeights = array_slice($rowHeights, $start, $end - $start + 1);
                $spanCount = $end - $start + 1;

                $expanded = [];
                $expandedHeights = [];

                foreach ($dataRows as $record) {
                    foreach ($templateRows as $ri => $row) {
                        $newRow = [];
                        foreach ($row as $cell) {
                            $newCell = $cell;
                            if (isset($cell['binding']['type']) && $cell['binding']['type'] === 'field') {
                                $fieldCode = $cell['binding']['fieldCode'] ?? '';
                                if (isset($record[$fieldCode])) {
                                    $newCell['value'] = $this->formatSubformValue($fieldCode, $record[$fieldCode]);
                                    $newCell['binding'] = null;
                                }
                            }
                            $newRow[] = $newCell;
                        }
                        $expanded[] = $newRow;
                        $expandedHeights[] = $templateHeights[$ri] ?? 24;
                    }
                }

                array_splice($cells, $start, $spanCount, $expanded);
                array_splice($rowHeights, $start, $spanCount, $expandedHeights);

                $rowDelta = count($expanded) - $spanCount;
                $merges = array_values(array_filter($merges, function ($m) use ($start, $end) {
                    return ! (($m['r1'] ?? 0) >= $start && ($m['r2'] ?? 0) <= $end);
                }));
                $merges = array_map(function ($m) use ($start, $spanCount, $rowDelta) {
                    if (($m['r1'] ?? 0) >= $start + $spanCount) {
                        $m['r1'] = ($m['r1'] ?? 0) + $rowDelta;
                        $m['r2'] = ($m['r2'] ?? 0) + $rowDelta;
                    }

                    return $m;
                }, $merges);
            }
        }

        return ['cells' => $cells, 'rowHeights' => $rowHeights, 'colWidths' => $colWidths, 'merges' => $merges];
    }

    private function joinRecords(array $region, array $subformValues): array
    {
        $tables = $region['tables'] ?? [];
        $primary = null;
        foreach ($tables as $t) {
            if ($t['isPrimary'] ?? false) {
                $primary = $t;
                break;
            }
        }
        if (! $primary) {
            return [];
        }

        $primaryData = $subformValues[$primary['subformFieldId']] ?? [];
        if (empty($primaryData)) {
            return [];
        }

        $mode = $region['mode'] ?? 'single';
        if ($mode === 'single') {
            return $primaryData;
        }

        $foreignTables = array_filter($tables, fn ($t) => ! ($t['isPrimary'] ?? false));
        if (empty($foreignTables)) {
            return $primaryData;
        }

        $result = [];
        foreach ($primaryData as $pRec) {
            $combinations = [[]];
            foreach ($foreignTables as $ft) {
                $fData = $subformValues[$ft['subformFieldId']] ?? [];
                $jc = $ft['joinCondition'] ?? null;
                if (! $jc) {
                    $matched = $fData;
                } else {
                    $pVal = $pRec[$jc['primaryFieldCode']] ?? null;
                    $matched = array_filter($fData, fn ($fRec) => ($fRec[$jc['foreignFieldCode']] ?? null) === $pVal);
                    $matched = array_values($matched);
                    if (empty($matched)) {
                        $matched = [[]];
                    }
                }
                $next = [];
                foreach ($combinations as $combo) {
                    foreach ($matched as $row) {
                        $next[] = array_merge($combo, [$row]);
                    }
                }
                $combinations = $next;
                \App\Support\Jdy2PrintLimits::assertJoinSize(count($combinations)); // jdy2-audit: Z-086 join combos
            }
            foreach ($combinations as $combo) {
                $merged = $pRec;
                foreach ($combo as $fRec) {
                    $merged = array_merge($merged, $fRec);
                }
                $result[] = $merged;
                \App\Support\Jdy2PrintLimits::assertJoinSize(count($result)); // jdy2-audit: Z-086 join rows
            }
        }

        return $result;
    }

    private function renderWatermark(array $printOptions): string
    {
        $text = $this->escape($printOptions['watermarkText'] ?? '');
        $opacity = max(0, min(1, (float) ($printOptions['watermarkOpacity'] ?? 20) / 100));
        $angle = max(-180, min(180, (int) ($printOptions['watermarkAngle'] ?? -30)));

        $html = '<div style="position:absolute;inset:0;z-index:10;pointer-events:none;overflow:hidden;display:flex;flex-wrap:wrap;align-content:space-around;justify-content:space-around;gap:40px;padding:20px;">';
        for ($i = 0; $i < 32; $i++) {
            $html .= "<span style=\"font-size:22px;color:#000;opacity:{$opacity};transform:rotate({$angle}deg);white-space:nowrap;user-select:none\">{$text}</span>";
        }
        $html .= '</div>';

        return $html;
    }

    private function buildPageCSS(array $paper, array $printOptions): string
    {
        $type = $paper['type'] ?? 'A4';
        if (! in_array($type, ['A3', 'A4', 'A5', 'B5'], true)) {
            $type = 'A4';
        }
        $orient = ($paper['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
        $margins = (array) ($paper['margins'] ?? []);
        $m = [
            'top' => $this->paperMargin($margins['top'] ?? 19.1),
            'right' => $this->paperMargin($margins['right'] ?? 17.8),
            'bottom' => $this->paperMargin($margins['bottom'] ?? 19.1),
            'left' => $this->paperMargin($margins['left'] ?? 17.8),
        ];

        return "<style>
@page { size: {$type} {$orient}; margin: {$m['top']}mm {$m['right']}mm {$m['bottom']}mm {$m['left']}mm; }
.print-page { position:relative; padding: {$m['top']}mm {$m['right']}mm {$m['bottom']}mm {$m['left']}mm; }
.print-table { width:100%; border-collapse:collapse; table-layout:fixed; }
.print-table td { padding:4px 6px; font-size:12px; line-height:1.4; word-break:break-all; vertical-align:middle; }
.print-table td img { max-width:100%; height:auto; }
.print-table td p { margin:2px 0; }
.print-table td table { width:100%; border-collapse:collapse; }
</style>";
    }

    private function paperMargin(mixed $value): float
    {
        return max(0, min(100, (float) $value));
    }

    public function setMemberNameMap(array $map): void
    {
        $this->memberNameMap = $map;
    }

    public function setDeptNameMap(array $map): void
    {
        $this->deptNameMap = $map;
    }

    private function formatSubformValue(string $fieldCode, mixed $val): string
    {
        $fieldDef = $this->fieldMap[$fieldCode] ?? null;
        if ($fieldDef) {
            $fieldType = $fieldDef['type'] ?? '';
            $settings = $fieldDef['specialSettings'] ?? [];
            $formatted = $this->formatByFieldType($fieldType, $val, $settings);
            if ($formatted !== null) {
                return $formatted;
            }
        }

        return $this->formatValue($val);
    }

    private function buildFieldDefMap(array $fieldDefinitions): array
    {
        $map = [];
        foreach ($fieldDefinitions as $fd) {
            $code = $fd['code'] ?? '';
            if ($code) {
                $map[$code] = $fd;
            }
        }

        return $map;
    }

    private function shouldRenderAsImage(string $fieldType, string $code, string $label, mixed $val): bool
    {
        if ($fieldType === 'signature_pad' || $fieldType === 'image_upload') {
            return true;
        }
        if ($this->isImageField($code, $label)) {
            return true;
        }
        if ($this->looksLikeSignatureValue($val)) {
            return true;
        }

        return false;
    }

    private function renderImageTag(string $imgUrl, array $imageConfig = []): string
    {
        $maxW = max(1, min(100, (int) ($imageConfig['maxWidthPercent'] ?? 100))).'%';
        $maxH = max(1, min(1000, (int) ($imageConfig['maxHeightPx'] ?? 200))).'px';
        $fit = $imageConfig['objectFit'] ?? 'contain';
        if (! in_array($fit, ['contain', 'cover', 'fill'], true)) {
            $fit = 'contain';
        }

        return '<img src="'.$this->escape($imgUrl).'" style="max-width:'.$maxW.';max-height:'.$maxH.';object-fit:'.$fit.'" />';
    }

    private function formatByFieldType(string $fieldType, mixed $val, array $settings): ?string
    {
        switch ($fieldType) {
            case 'select':
            case 'radio':
                $optMap = $this->buildOptionMap($settings['options'] ?? []);

                return $optMap[(string) $val] ?? (string) $val;

            case 'checkbox':
            case 'multi_select':
                if (! is_array($val)) {
                    return (string) $val;
                }
                $optMap = $this->buildOptionMap($settings['options'] ?? []);

                return implode('、', array_map(fn ($v) => $optMap[(string) $v] ?? (string) $v, $val));

            case 'date_range':
                if (! is_array($val)) {
                    return (string) $val;
                }

                return implode(' ~ ', array_filter($val, fn ($v) => $v !== null && $v !== ''));

            case 'member_picker':
                $id = (string) $val;

                return $this->memberNameMap[$id] ?? $id;

            case 'member_multi':
                $ids = is_string($val) ? explode(',', $val) : (is_array($val) ? $val : []);

                return implode('、', array_map(fn ($id) => $this->memberNameMap[trim((string) $id)] ?? trim((string) $id), $ids));

            case 'department_picker':
                $id = (int) $val;

                return $this->deptNameMap[$id] ?? (string) $val;

            case 'department_multi':
                $ids = is_string($val) ? explode(',', $val) : (is_array($val) ? $val : []);

                return implode('、', array_map(fn ($id) => $this->deptNameMap[(int) trim((string) $id)] ?? trim((string) $id), $ids));

            case 'select_data':
                return $this->formatSelectData($val);

            case 'attachment':
                return $this->formatAttachment($val);

            case 'number':
                return $this->formatNumber($val, $settings);

            default:
                return null;
        }
    }

    private function buildOptionMap(array $options): array
    {
        $map = [];
        foreach ($options as $opt) {
            if (is_array($opt) && isset($opt['value'])) {
                $map[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
            }
        }

        return $map;
    }

    private function formatSelectData(mixed $val): string
    {
        if (! is_array($val)) {
            return '';
        }
        $snapshot = $val['displaySnapshot'] ?? null;
        if (! $snapshot || ! is_array($snapshot)) {
            if (isset($val['mongoInstanceId'])) {
                return '已选择';
            }

            return '';
        }
        $parts = [];
        foreach ($snapshot as $k => $v) {
            if ($v !== null && $v !== '' && ! is_array($v)) {
                $parts[] = $k.': '.$v;
            }
        }

        return implode('  |  ', $parts);
    }

    private function formatAttachment(mixed $val): string
    {
        if (! is_array($val)) {
            return '';
        }
        $names = [];
        foreach ($val as $item) {
            if (is_array($item) && ! empty($item['name'])) {
                $names[] = (string) $item['name'];
            }
        }

        return implode('、', $names);
    }

    private function formatNumber(mixed $val, array $settings): ?string
    {
        if (! is_numeric($val)) {
            return null;
        }
        $num = (float) $val;
        $precision = $settings['precision'] ?? null;
        $keepDecimal = $settings['keepDecimalDigits'] ?? false;
        $showThousands = $settings['showThousandsSeparator'] ?? false;

        if ($keepDecimal && is_numeric($precision)) {
            $text = number_format($num, (int) $precision, '.', '');
        } else {
            $text = (string) $val;
        }

        if ($showThousands) {
            $parts = explode('.', $text, 2);
            $parts[0] = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $text = implode('.', $parts);
        }

        $unit = $settings['unit'] ?? '';
        if ($unit) {
            $text .= ' '.$unit;
        }

        return $text;
    }

    private function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function wrapFullHTML(string $body, array $paper): string
    {
        return "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>打印</title></head><body style='margin:0;padding:0'>{$body}</body></html>";
    }
}

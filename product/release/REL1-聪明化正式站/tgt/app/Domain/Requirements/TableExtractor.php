<?php

namespace App\Domain\Requirements;

use Throwable;
use XMLReader;
use ZipArchive;

/**
 * 从表格类附件里抽「完整数据」（契约 30 · 第 3 节）：xlsx / csv / txt / md 表 / docx 表 → 每张表的列、每列去重后的全部取值。
 *
 * 与 LocalExtractor 的分工：那边给模型看的是「文字」（前几十行就够看懂结构），这边给程序用的是「数据」——
 * 选项由程序从这里取，不让模型抄，所以不能截断、不能错列。
 *
 * 安全边界（附件是不可信输入）：
 *  - 压缩炸弹：每个条目边解压边落临时文件，按真正解出来的字节计数，单条目 / 全部条目都有上限，到了就停；
 *  - 超大表：行数、列数、单元格数、单元格长度、去重值个数都有上限，到了按已读到的算并标 truncated；
 *  - XML：不展开外部实体、不联网（XMLReader 默认不替换实体，另加 LIBXML_NONET）；
 *  - 公式：只取 Excel 已经算好的结果，绝不求值；像公式的文字不会进选项（见 cleanValue）；
 *  - 编码：UTF-8 / UTF-16（带 BOM）/ GB18030 都认，认不出的字节丢掉，不抛错。
 */
final class TableExtractor
{
    public const MAX_ENTRY_BYTES = 80 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 160 * 1024 * 1024;

    public const MAX_SHEETS = 20;

    public const MAX_ROWS = 50_000;

    public const MAX_COLUMNS = 100;

    public const MAX_CELLS = 600_000;

    public const MAX_SHARED_STRINGS = 200_000;

    public const MAX_CELL_CHARS = 200;

    /** 每列最多存多少个去重值；超出只记数量（契约） */
    public const MAX_DISTINCT = 1000;

    /** 去重计数最多数到多少（再多就只说「超过」，不为了计数占内存） */
    public const MAX_DISTINCT_COUNTED = 20_000;

    /** 一份附件最多存多少字的取值（落库用，防止一行记录几十 MB） */
    public const MAX_STORED_CHARS = 1_500_000;

    private int $cells = 0;

    private int $bytes = 0;

    private bool $truncated = false;

    /** 下面三样只给 allRows() 用：文件中途坏了 / 字符串表没读全、超出张数没读的表、隐藏没读的表 */
    private bool $broken = false;

    private int $skippedSheets = 0;

    private int $hiddenSheets = 0;

    public static function supports(string $ext): bool
    {
        return in_array(strtolower($ext), ['xlsx', 'csv', 'tsv', 'txt', 'md', 'docx'], true);
    }

    /**
     * @return array{sheets: list<array{name: string, columns: list<array<string, mixed>>, row_count: int}>, truncated: bool}
     */
    public function extract(string $bytes, string $ext): array
    {
        $this->cells = 0;
        $this->bytes = 0;
        $this->truncated = false;

        try {
            $grids = match (strtolower($ext)) {
                'xlsx' => $this->xlsx($bytes),
                'docx' => $this->docx($bytes),
                'csv', 'tsv' => $this->csv(self::toUtf8($bytes)),
                'txt', 'md' => $this->text(self::toUtf8($bytes)),
                default => [],
            };
        } catch (Throwable) {
            // 坏文件按「没有表格」处理：附件识别那条路会告诉用户读不出来
            $grids = [];
        }

        return $this->finish($grids);
    }

    /** 已经抽成文字的材料（PDF / PPT / 第三方解析结果）里的表格 */
    public function extractText(string $text): array
    {
        $this->cells = 0;
        $this->truncated = false;

        return $this->finish($this->text(self::toUtf8($text)));
    }

    /**
     * 只要原始行（LocalExtractor 用它给模型看前几十行，列不会错位）。
     *
     * @return list<array{name: string, rows: list<list<string>>}>
     */
    public function xlsxRows(string $bytes): array
    {
        $this->cells = 0;
        $this->bytes = 0;
        $this->truncated = false;

        try {
            return array_map(static fn (array $g): array => ['name' => $g['name'], 'rows' => $g['rows']], $this->xlsx($bytes));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * 全部原始行 + 有没有读全（平台 AI 配置助手用：没读全必须告诉用户）。truncated = 实际行数可能比读到的多。
     *
     * @return array{sheets: list<array{name: string, rows: list<list<string>>}>, truncated: bool, skipped: int, hidden: int}
     */
    public function allRows(string $bytes, string $ext): array
    {
        $this->cells = $this->bytes = $this->skippedSheets = $this->hiddenSheets = 0;
        $this->truncated = $this->broken = false;

        try {
            $grids = strtolower($ext) === 'xlsx' ? $this->xlsx($bytes) : $this->csv(self::toUtf8($bytes));
        } catch (Throwable) {
            $grids = [];
        }

        return ['sheets' => array_map(static fn (array $g): array => ['name' => $g['name'], 'rows' => $g['rows']], $grids),
            'truncated' => $this->truncated || $this->broken, 'skipped' => $this->skippedSheets, 'hidden' => $this->hiddenSheets];
    }

    // ---------- 编码与清洗 ----------

    public static function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        } elseif (str_starts_with($bytes, "\xFF\xFE")) {
            $bytes = (string) @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($bytes, "\xFE\xFF")) {
            $bytes = (string) @mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $converted = mb_check_encoding($bytes, 'GB18030') ? @mb_convert_encoding($bytes, 'UTF-8', 'GB18030') : false;
            // 既不是 UTF-8 也不是 GB18030：丢掉坏字节，剩下能读的照样用
            $bytes = is_string($converted) ? $converted : mb_scrub($bytes, 'UTF-8');
        }

        return str_replace("\0", '', $bytes);
    }

    /**
     * 单元格取值清洗。选项以后可能被导出成 Excel，所以像公式的文字（=HYPERLINK(…)、@SUM(…)、+cmd|…）不能原样留下。
     */
    public static function cleanValue(string $value): string
    {
        $value = mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
        // 控制字符、零宽字符、双向控制符（能把显示顺序倒过来骗人）
        $value = (string) preg_replace('/[\x{00}-\x{1F}\x{7F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/[\s\x{00A0}\x{3000}]+/u', ' ', $value));

        if ($value === '') {
            return '';
        }

        // + 和 - 开头的正常取值很多（+86、-5℃、-），只有后面跟着函数调用 / 管道命令才算公式
        if (preg_match('/^[=@]/u', $value) === 1 || preg_match('/^[+\-]\s*[A-Za-z_][\w.]*\s*[(|!]/u', $value) === 1) {
            return '';
        }

        return mb_substr($value, 0, self::MAX_CELL_CHARS);
    }

    // ---------- xlsx ----------

    /** @return list<array{name: string, rows: list<list<string>>, spans?: list<array{0: int, 1: int, 2: int, 3: int}>}> */
    private function xlsx(string $bytes): array
    {
        $zipFile = $this->tempFile($bytes);

        if ($zipFile === null) {
            return [];
        }

        $zip = new ZipArchive;

        try {
            if ($zip->open($zipFile, ZipArchive::RDONLY) !== true) {
                return [];
            }

            $sheets = $this->sheetList($zip);
            $shared = $this->sharedStrings($zip);
            $dateStyles = $this->dateStyles($zip);
            $grids = [];
            $this->skippedSheets = max(0, count($sheets) - self::MAX_SHEETS);

            foreach (array_slice($sheets, 0, self::MAX_SHEETS) as $sheet) {
                $grid = $this->worksheet($zip, $sheet['path'], $shared, $dateStyles, $sheet['date1904']);

                if ($grid['rows'] !== []) {
                    $grids[] = ['name' => $sheet['name']] + $grid;
                }
            }

            return $grids;
        } finally {
            // 先删文件：没打开成功的 ZipArchive 一调 close() 就抛错，放在后面文件会留在临时目录
            @unlink($zipFile);
            if ($zip->filename !== '') {
                $zip->close();
            }
        }
    }

    /**
     * 工作表清单，按工作簿里的顺序，名字和文件靠 rels 对应（靠文件序号猜会在表被拖动过之后张冠李戴）。
     * 隐藏的表不读：用户在 Excel 里看不到它，拿里面的数据做选项会吓到人。
     *
     * @return list<array{name: string, path: string, date1904: bool}>
     */
    private function sheetList(ZipArchive $zip): array
    {
        $workbook = $this->smallEntry($zip, 'xl/workbook.xml');
        $rels = [];

        if (preg_match_all('#<Relationship\b([^>]*)/?>#', $this->smallEntry($zip, 'xl/_rels/workbook.xml.rels'), $m)) {
            foreach ($m[1] as $attrs) {
                $id = self::attr($attrs, 'Id');
                $target = self::attr($attrs, 'Target');

                if ($id !== '' && $target !== '') {
                    $rels[$id] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.preg_replace('#^\./#', '', $target);
                }
            }
        }

        $date1904 = preg_match('#<workbookPr\b[^>]*date1904="(1|true)"#', $workbook) === 1;
        $sheets = [];

        if (preg_match_all('#<(?:\w+:)?sheet\b([^>]*)/?>#', $workbook, $m)) {
            foreach ($m[1] as $i => $attrs) {
                if (in_array(self::attr($attrs, 'state'), ['hidden', 'veryHidden'], true)) {
                    $this->hiddenSheets++;

                    continue;
                }

                $path = $rels[self::attr($attrs, 'r:id')] ?? 'xl/worksheets/sheet'.($i + 1).'.xml';

                if ($zip->locateName($path) === false) {
                    continue;
                }

                $name = self::cleanValue(self::attr($attrs, 'name'));
                $sheets[] = ['name' => $name !== '' ? $name : 'Sheet'.($i + 1), 'path' => $path, 'date1904' => $date1904];
            }
        }

        if ($sheets !== []) {
            return $sheets;
        }

        // 工作簿清单读不出来：按文件名兜底
        for ($i = 1; $i <= self::MAX_SHEETS; $i++) {
            if ($zip->locateName("xl/worksheets/sheet{$i}.xml") !== false) {
                $sheets[] = ['name' => "Sheet{$i}", 'path' => "xl/worksheets/sheet{$i}.xml", 'date1904' => $date1904];
            }
        }

        return $sheets;
    }

    /** @return list<string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        $out = [];

        $this->readXml($zip, 'xl/sharedStrings.xml', function (XMLReader $r) use (&$out): bool {
            if ($r->nodeType !== XMLReader::ELEMENT || $r->localName !== 'si') {
                return true;
            }

            $out[] = $this->inlineText($r, 'si');

            return count($out) < self::MAX_SHARED_STRINGS;
        });
        $this->broken = $this->broken || count($out) >= self::MAX_SHARED_STRINGS;

        return $out;
    }

    /** 当前元素里所有 <t> 的文字（跳过拼音标注 rPh） */
    private function inlineText(XMLReader $r, string $until): string
    {
        if ($r->isEmptyElement) {
            return '';
        }

        $text = '';
        $inT = false;
        $inPh = false;

        while (@$r->read()) {
            if ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === $until) {
                    break;
                }
                $inT = $r->localName === 't' ? false : $inT;
                $inPh = $r->localName === 'rPh' ? false : $inPh;
            } elseif ($r->nodeType === XMLReader::ELEMENT) {
                $inT = $r->localName === 't' && ! $r->isEmptyElement ? true : $inT;
                $inPh = $r->localName === 'rPh' && ! $r->isEmptyElement ? true : $inPh;
            } elseif ($inT && ! $inPh && strlen($text) < 4000) {
                $text .= $r->value;
            }
        }

        return $text;
    }

    /** @return array<int, true> 样式序号 → 是日期 */
    private function dateStyles(ZipArchive $zip): array
    {
        $xml = $this->smallEntry($zip, 'xl/styles.xml');
        $custom = [];

        if (preg_match_all('#<numFmt\b([^>]*)/?>#', $xml, $m)) {
            foreach ($m[1] as $attrs) {
                $code = (string) preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./u', '', self::attr($attrs, 'formatCode'));

                if (preg_match('/[ymdhs年月日]/iu', $code) === 1 && ! str_contains($code, '#') && ! str_contains($code, '0.0')) {
                    $custom[(int) self::attr($attrs, 'numFmtId')] = true;
                }
            }
        }

        $styles = [];

        if (preg_match('#<cellXfs\b[^>]*>(.*?)</cellXfs>#s', $xml, $x) && preg_match_all('#<xf\b([^>]*?)/?>#', $x[1], $m)) {
            foreach ($m[1] as $i => $attrs) {
                $fmt = (int) self::attr($attrs, 'numFmtId');

                if (isset($custom[$fmt]) || ($fmt >= 14 && $fmt <= 22) || ($fmt >= 27 && $fmt <= 36) || ($fmt >= 45 && $fmt <= 47) || ($fmt >= 50 && $fmt <= 58)) {
                    $styles[$i] = true;
                }
            }
        }

        return $styles;
    }

    /**
     * @param  list<string>  $shared
     * @param  array<int, true>  $dateStyles
     * @return array{rows: list<list<string>>, spans: list<array{0: int, 1: int, 2: int, 3: int}>}
     */
    private function worksheet(ZipArchive $zip, string $path, array $shared, array $dateStyles, bool $date1904): array
    {
        $rows = [];
        $numbers = [];
        $merges = [];
        $rowNo = 0;
        $current = [];
        $colNo = -1;

        $flush = function () use (&$rows, &$numbers, &$current, &$rowNo): void {
            if ($current !== []) {
                $rows[] = self::dense($current);
                $numbers[$rowNo] = count($rows) - 1;
                $current = [];
            }
        };

        $this->readXml($zip, $path, function (XMLReader $r) use (&$rows, &$current, &$rowNo, &$colNo, &$merges, $flush, $shared, $dateStyles, $date1904): bool {
            if ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === 'row') {
                    $flush();
                }

                return true;
            }

            if ($r->nodeType !== XMLReader::ELEMENT) {
                return true;
            }

            if ($r->localName === 'row') {
                $flush();
                $given = (int) $r->getAttribute('r');
                $rowNo = $given > 0 ? $given : $rowNo + 1;
                $colNo = -1;

                if (count($rows) >= self::MAX_ROWS || $this->cells >= self::MAX_CELLS) {
                    $this->truncated = true;

                    return false;
                }

                return true;
            }

            if ($r->localName === 'mergeCell' && count($merges) < 2000) {
                $merges[] = (string) $r->getAttribute('ref');

                return true;
            }

            if ($r->localName !== 'c') {
                return true;
            }

            // 空单元格不会出现在 XML 里，必须按单元格坐标落列；按出现顺序数会整列错位
            $ref = (string) $r->getAttribute('r');
            $colNo = $ref !== '' ? self::columnIndex($ref) : $colNo + 1;
            $type = (string) $r->getAttribute('t');
            $style = (int) $r->getAttribute('s');
            $value = $this->cellValue($r, $type);

            if ($colNo < 0 || $colNo >= self::MAX_COLUMNS) {
                $this->truncated = $this->truncated || $value !== '';

                return true;
            }

            if ($type === 's') {
                $value = $shared[(int) $value] ?? '';
            } elseif ($type === 'b') {
                $value = $value === '' ? '' : ($value === '1' ? '是' : '否');
            } elseif ($type === 'e') {
                $value = '';
            } elseif (($type === '' || $type === 'n') && is_numeric($value)) {
                $value = isset($dateStyles[$style]) ? self::excelDate((float) $value, $date1904) : self::number($value);
            }

            $value = self::cleanValue($value);

            if ($value !== '') {
                $current[$colNo] = $value;
                $this->cells++;
            }

            return true;
        });

        $flush();

        return ['rows' => $rows, 'spans' => self::spans($merges, $numbers)];
    }

    /** 一个 <c> 里的值：<v> 或内联字符串；公式本身（<f>）不看 */
    private function cellValue(XMLReader $r, string $type): string
    {
        if ($r->isEmptyElement) {
            return '';
        }

        $value = '';
        $in = '';

        while (@$r->read()) {
            if ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === 'c') {
                    break;
                }
                $in = '';
            } elseif ($r->nodeType === XMLReader::ELEMENT) {
                if ($r->localName === 'is') {
                    $value = $this->inlineText($r, 'is');
                } else {
                    $in = $r->isEmptyElement ? '' : $r->localName;
                }
            } elseif ($in === 'v' && strlen($value) < 4000) {
                $value .= $r->value;
            }
        }

        return trim($value);
    }

    /**
     * @param  list<string>  $merges
     * @param  array<int, int>  $numbers  Excel 行号 → 我们的行下标
     * @return list<array{0: int, 1: int, 2: int, 3: int}>  [起行, 止行, 起列, 止列]（我们的下标）
     */
    private static function spans(array $merges, array $numbers): array
    {
        $out = [];

        foreach ($merges as $ref) {
            if (preg_match('/^([A-Z]{1,3})(\d{1,7}):([A-Z]{1,3})(\d{1,7})$/', $ref, $m) !== 1 || ! isset($numbers[(int) $m[2]])) {
                continue;
            }

            $from = $numbers[(int) $m[2]];
            $to = $from;

            for ($n = (int) $m[2] + 1; $n <= min((int) $m[4], (int) $m[2] + 5000); $n++) {
                $to = $numbers[$n] ?? $to;
            }

            $out[] = [$from, $to, self::columnIndex($m[1]), min(self::columnIndex($m[3]), self::MAX_COLUMNS - 1)];
        }

        return $out;
    }

    private static function columnIndex(string $ref): int
    {
        $n = 0;

        foreach (str_split(strtoupper((string) preg_replace('/[^A-Za-z].*$/', '', $ref))) as $ch) {
            if ($ch === '') {
                return -1;
            }
            $n = $n * 26 + (ord($ch) - 64);

            if ($n > 20_000) {
                return 20_000;
            }
        }

        return $n - 1;
    }

    /** 0.30000000000000004 → 0.3；整数保持原样，不变成科学计数法 */
    private static function number(string $raw): string
    {
        if (preg_match('/^-?\d{1,18}$/', $raw) === 1) {
            return $raw;
        }

        $value = (float) $raw;

        if (! is_finite($value)) {
            return '';
        }

        return abs($value) >= 1e15 || ($value !== 0.0 && abs($value) < 1e-6)
            ? (string) $value
            : (rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.') ?: '0');
    }

    private static function excelDate(float $serial, bool $date1904): string
    {
        if ($serial < 0 || $serial > 2_958_466) {
            return '';
        }

        $days = $serial + ($date1904 ? 1462 : 0);
        $seconds = (int) round(($days - 25569) * 86400);
        $fraction = $days - floor($days);

        if ($days < 1) {
            return gmdate('H:i', $seconds);
        }

        return gmdate($fraction > 0.000005 ? 'Y-m-d H:i' : 'Y-m-d', $seconds);
    }

    // ---------- docx 表格 ----------

    /** @return list<array{name: string, rows: list<list<string>>}> */
    private function docx(string $bytes): array
    {
        $zipFile = $this->tempFile($bytes);

        if ($zipFile === null) {
            return [];
        }

        $zip = new ZipArchive;
        $grids = [];
        $paragraphs = [];

        try {
            if ($zip->open($zipFile, ZipArchive::RDONLY) !== true) {
                return [];
            }

            $depth = 0;
            $rows = [];
            $row = [];
            $cell = '';
            $span = 1;
            $continued = false;
            $paragraph = '';
            $title = '';
            $inText = false;

            $this->readXml($zip, 'word/document.xml', function (XMLReader $r) use (&$grids, &$paragraphs, &$depth, &$rows, &$row, &$cell, &$span, &$continued, &$paragraph, &$title, &$inText): bool {
                $name = $r->localName;

                if ($r->nodeType === XMLReader::ELEMENT) {
                    if ($name === 'tbl') {
                        $depth++;

                        if ($depth === 1) {
                            $rows = [];
                        }
                    } elseif ($depth === 1 && $name === 'tr') {
                        $row = [];
                    } elseif ($depth === 1 && $name === 'tc') {
                        [$cell, $span, $continued] = ['', 1, false];
                    } elseif ($depth === 1 && $name === 'gridSpan') {
                        $span = max(1, min(self::MAX_COLUMNS, (int) $r->getAttribute('w:val')));
                    } elseif ($depth === 1 && $name === 'vMerge') {
                        $continued = $r->getAttribute('w:val') !== 'restart';
                    } elseif ($name === 't') {
                        $inText = ! $r->isEmptyElement;
                    } elseif (in_array($name, ['tab', 'br'], true)) {
                        $depth > 0 ? $cell .= ' ' : $paragraph .= ' ';
                    }

                    return true;
                }

                if ($r->nodeType === XMLReader::END_ELEMENT) {
                    if ($name === 't') {
                        $inText = false;
                    } elseif ($name === 'p' && $depth === 0) {
                        $paragraph = trim($paragraph);

                        if ($paragraph !== '') {
                            $title = $paragraph;

                            if (count($paragraphs) < 5000) {
                                $paragraphs[] = $paragraph;
                            }
                        }
                        $paragraph = '';
                    } elseif ($name === 'p') {
                        $cell .= ' ';
                    } elseif ($name === 'tc' && $depth === 1) {
                        $at = count($row);
                        $value = self::cleanValue($cell);

                        if ($continued && $rows !== []) {
                            $value = $rows[count($rows) - 1][$at] ?? '';
                        }

                        for ($i = 0; $i < $span && count($row) < self::MAX_COLUMNS; $i++) {
                            $row[] = $i === 0 ? $value : '';
                        }
                        $this->cells++;
                    } elseif ($name === 'tr' && $depth === 1) {
                        if (array_filter($row, static fn (string $v): bool => $v !== '') !== []) {
                            $rows[] = $row;
                        }
                    } elseif ($name === 'tbl') {
                        $depth = max(0, $depth - 1);

                        if ($depth === 0 && $rows !== []) {
                            $grids[] = [
                                'name' => $title !== '' && mb_strlen($title) <= 30 ? self::cleanValue($title) : '表格'.(count($grids) + 1),
                                'rows' => $rows,
                            ];
                            $title = '';
                        }
                    }

                    if (count($rows) >= self::MAX_ROWS || $this->cells >= self::MAX_CELLS || count($grids) >= self::MAX_SHEETS) {
                        $this->truncated = true;

                        return false;
                    }

                    return true;
                }

                if ($inText) {
                    if ($depth > 0) {
                        $cell .= strlen($cell) < 4000 ? $r->value : '';
                    } else {
                        $paragraph .= strlen($paragraph) < 4000 ? $r->value : '';
                    }
                }

                return true;
            });
        } finally {
            // 先删文件：没打开成功的 ZipArchive 一调 close() 就抛错，放在后面文件会留在临时目录
            @unlink($zipFile);
            if ($zip->filename !== '') {
                $zip->close();
            }
        }

        $inline = $this->labelledLists($paragraphs);

        if ($inline !== null) {
            $grids[] = $inline;
        }

        return $grids;
    }

    // ---------- csv / 文本 ----------

    /** @return list<array{name: string, rows: list<list<string>>}> */
    private function csv(string $text): array
    {
        $delimiter = self::sniffDelimiter($text);
        $fh = fopen('php://temp/maxmemory:4194304', 'r+b');

        if ($fh === false) {
            return [];
        }

        try {
            fwrite($fh, $text);
            rewind($fh);
            $rows = [];

            while (($record = fgetcsv($fh, null, $delimiter, '"', '')) !== false) {
                if (count($rows) >= self::MAX_ROWS || $this->cells >= self::MAX_CELLS) {
                    $this->truncated = true;

                    break;
                }

                $row = array_map(static fn ($v): string => self::cleanValue((string) $v), array_slice($record, 0, self::MAX_COLUMNS));
                $this->truncated = $this->truncated || count($record) > self::MAX_COLUMNS;

                if (array_filter($row, static fn (string $v): bool => $v !== '') !== []) {
                    $rows[] = $row;
                    $this->cells += count($row);
                }
            }
        } finally {
            fclose($fh);
        }

        return $rows === [] ? [] : [['name' => '', 'rows' => $rows]];
    }

    private static function sniffDelimiter(string $text): string
    {
        $lines = array_slice(array_values(array_filter(preg_split('/\r\n|\r|\n/', mb_strcut($text, 0, 20000, 'UTF-8')) ?: [], static fn (string $l): bool => trim($l) !== '')), 0, 10);
        $best = ',';
        $bestScore = 0;

        foreach ([',', "\t", ';', '|'] as $d) {
            $counts = array_map(static fn (string $l): int => substr_count($l, $d), $lines);
            $score = $counts === [] ? 0 : min($counts) * 100 + max($counts);

            if ($score > $bestScore) {
                [$best, $bestScore] = [$d, $score];
            }
        }

        return $best;
    }

    /**
     * 文字材料里的表格：Markdown 表、从 Excel 粘贴来的制表符表、「部门：综合部、生产部」这种列举、一行一个的清单。
     *
     * @return list<array{name: string, rows: list<list<string>>}>
     */
    private function text(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text, self::MAX_ROWS + 1) ?: [];

        if (count($lines) > self::MAX_ROWS) {
            $this->truncated = true;
            array_pop($lines);
        }

        $grids = [];
        $loose = [];
        $block = [];
        $mode = '';
        $title = '';

        $flush = function () use (&$grids, &$block, &$mode, &$title, &$loose): void {
            if (count($block) >= 2 && max(array_map('count', $block)) >= 2) {
                $grids[] = ['name' => $title, 'rows' => $block];
                $title = '';
            } else {
                foreach ($block as $row) {
                    $loose[] = implode(' ', $row);
                }
            }
            $block = [];
            $mode = '';
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                $flush();

                continue;
            }

            $kind = match (true) {
                substr_count($trimmed, '|') >= 2 || (str_contains($trimmed, '|') && $mode === 'md') => 'md',
                str_contains(rtrim($line), "\t") => 'tsv',
                default => '',
            };

            if ($kind === '') {
                $flush();
                $loose[] = $trimmed;
                $heading = trim((string) preg_replace('/^#{1,6}\s*|[:：]$/u', '', $trimmed));
                $title = mb_strlen($heading) <= 30 ? $heading : '';

                continue;
            }

            if ($mode !== '' && $mode !== $kind) {
                $flush();
            }

            $mode = $kind;

            if ($kind === 'md') {
                // 表头下面那行 |---|:--:| 是分隔线，不是数据
                if (preg_match('/^\|?[\s:\-|]+\|?$/', $trimmed) === 1 && str_contains($trimmed, '-')) {
                    continue;
                }
                $cells = explode('|', trim($trimmed, '|'));
            } else {
                $cells = explode("\t", $line);
            }

            if ($this->cells >= self::MAX_CELLS || count($grids) >= self::MAX_SHEETS) {
                $this->truncated = true;

                break;
            }

            $row = array_map(static fn (string $v): string => self::cleanValue((string) preg_replace('/\*\*|`/', '', $v)), array_slice($cells, 0, self::MAX_COLUMNS));

            if (array_filter($row, static fn (string $v): bool => $v !== '') !== []) {
                $block[] = $row;
                $this->cells += count($row);
            }
        }

        $flush();

        $inline = $this->labelledLists($loose);

        if ($inline !== null) {
            $grids[] = $inline;
        } elseif ($grids === []) {
            $list = $this->plainList($loose);

            if ($list !== null) {
                $grids[] = $list;
            }
        }

        return $grids;
    }

    /**
     * 「部门：综合部、生产部、财务部」「状态分为：在职 / 离职」→ 一列一个名字。
     *
     * @param  list<string>  $lines
     */
    private function labelledLists(array $lines): ?array
    {
        $columns = [];

        foreach ($lines as $line) {
            if (count($columns) >= self::MAX_COLUMNS
                || preg_match('/^[\s\-*•·\d.、()（）]*([\x{4e00}-\x{9fa5}A-Za-z][^:：，,。;；]{0,19}?)(?:包括|分为|有|选项)?\s*[:：]\s*(.{2,2000})$/u', trim($line), $m) !== 1) {
                continue;
            }

            $items = self::splitList($m[2]);

            if (count($items) >= 2) {
                $columns[self::cleanValue($m[1])] = $items;
            }
        }

        unset($columns['']);

        if ($columns === []) {
            return null;
        }

        $rows = [array_map('strval', array_keys($columns))];

        for ($i = 0, $n = max(array_map('count', $columns)); $i < $n; $i++) {
            $rows[] = array_map(static fn (array $items): string => $items[$i] ?? '', array_values($columns));
        }

        return ['name' => '文中列举', 'rows' => $rows, 'header' => true, 'listed' => true];
    }

    /**
     * 把「A、B、C」拆成条目。条目太长、带句子标点的不是列举，返回空数组。
     *
     * @return list<string>
     */
    public static function splitList(string $text): array
    {
        $text = trim((string) preg_replace('/[。.；;]\s*$/u', '', trim($text)));
        $parts = preg_split('/\s*[、\/|]\s*/u', $text) ?: [];

        if (count($parts) < 2) {
            $parts = preg_split('/\s*[,，;；]\s*/u', $text) ?: [];
        }

        $out = [];

        foreach ($parts as $part) {
            $part = self::cleanValue(Names::trim((string) preg_replace('/(等等|等)$/u', '', trim($part)), '"\'“”「」『』'));

            if ($part === '') {
                continue;
            }
            if (mb_strlen($part) > 30 || preg_match('/[。；;:：]/u', $part) === 1) {
                return [];
            }
            $out[$part] = true;
        }

        return array_map('strval', array_keys($out));
    }

    /** @param  list<string>  $lines 一行一个的名单 */
    private function plainList(array $lines): ?array
    {
        $values = [];

        foreach ($lines as $line) {
            $value = self::cleanValue((string) preg_replace('/^\s*(?:[-*•·]|\d{1,4}[.、)）])\s*/u', '', $line));

            if ($value === '') {
                continue;
            }
            // 有一行像句子，这份材料就是说明文字，不是名单
            if (mb_strlen($value) > 30 || preg_match('/[，。；！？,!?]/u', $value) === 1) {
                return null;
            }
            $values[] = [$value];
        }

        return count($values) >= 2 ? ['name' => '', 'rows' => $values] : null;
    }

    // ---------- 行 → 列 ----------

    /**
     * @param  list<array<string, mixed>>  $grids
     * @return array{sheets: list<array<string, mixed>>, truncated: bool}
     */
    private function finish(array $grids): array
    {
        $sheets = [];
        $budget = self::MAX_STORED_CHARS;

        foreach ($grids as $grid) {
            $sheet = $this->columns($grid, $budget);

            if ($sheet !== null) {
                $sheets[] = $sheet;
            }
        }

        return ['sheets' => $sheets, 'truncated' => $this->truncated];
    }

    private function columns(array $grid, int &$budget): ?array
    {
        $rows = $grid['rows'];
        $spans = $grid['spans'] ?? [];
        [$names, $dataFrom] = self::header($rows, $spans, (bool) ($grid['header'] ?? false));

        if ($names === []) {
            return null;
        }

        // 纵向合并的单元格：值只写在第一格，下面几行补上，否则「部门」一列大半是空的
        foreach ($spans as [$top, $bottom, $left]) {
            if ($bottom > $top && $top >= $dataFrom && isset($rows[$top][$left])) {
                for ($i = $top + 1; $i <= $bottom; $i++) {
                    if (isset($rows[$i]) && ($rows[$i][$left] ?? '') === '') {
                        $rows[$i] = array_pad($rows[$i], $left + 1, '');
                        $rows[$i][$left] = $rows[$top][$left];
                    }
                }
            }
        }

        $columns = [];
        $rowCount = max(0, count($rows) - $dataFrom);

        foreach ($names as $at => $name) {
            $seen = [];
            $filled = 0;

            for ($i = $dataFrom, $n = count($rows); $i < $n; $i++) {
                $value = $rows[$i][$at] ?? '';

                if ($value === '') {
                    continue;
                }
                $filled++;

                if (count($seen) < self::MAX_DISTINCT_COUNTED) {
                    $seen[$value] = true;
                }
            }

            if ($name === '' && $filled === 0) {
                continue;
            }

            $distinct = [];

            // 数组键会把 "001" 以外的纯数字变成 int，取出来统一转回字符串
            foreach (array_keys($seen) as $value) {
                $value = (string) $value;
                $budget -= mb_strlen($value) + 4;

                if (count($distinct) >= self::MAX_DISTINCT || $budget < 0) {
                    $this->truncated = $this->truncated || $budget < 0;

                    break;
                }
                $distinct[] = $value;
            }

            $title = $name !== '' ? $name : '第'.($at + 1).'列';
            $columns[] = [
                'name' => $title,
                'distinct' => $distinct,
                'distinct_count' => count($seen),
                'filled' => $filled,
                'samples' => array_slice($distinct, 0, 5),
                'type_guess' => TypeGuess::guess($title, $distinct, count($seen), $filled, (bool) ($grid['listed'] ?? false)),
            ];
        }

        return $columns === [] ? null : ['name' => (string) $grid['name'], 'columns' => $columns, 'row_count' => $rowCount];
    }

    /**
     * 找表头：前 10 行里第一行「填得够满」的（上面的大标题只占一格）。认不出表头时按「第 N 列」。
     *
     * @param  list<list<string>>  $rows
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $spans
     * @return array{0: array<int, string>, 1: int}  [列下标 → 列名, 数据从第几行开始]
     */
    private static function header(array $rows, array $spans, bool $certain): array
    {
        if ($rows === []) {
            return [[], 0];
        }

        $filled = static fn (array $row): int => count(array_filter($row, static fn (string $v): bool => $v !== ''));
        $head = array_slice($rows, 0, 10);
        $width = max(array_map('count', array_slice($rows, 0, 200)));
        $most = max(array_map($filled, $head));
        $at = 0;

        foreach ($head as $i => $row) {
            if ($filled($row) >= max(1, (int) ceil($most * 0.6))) {
                $at = $i;

                break;
            }
        }

        $names = array_map(static fn (string $v): string => mb_substr(Names::trim($v, '*＊:：'), 0, 40), array_pad($rows[$at], $width, ''));

        if (! $certain && ! self::looksLikeHeader($names, array_slice($rows, $at + 1, 50), $width)) {
            return [$width === 1 ? ['名称'] : array_fill(0, $width, ''), $at];
        }

        // 两层表头：「人员」横跨「姓名」「电话」两列 → 用下一行的名字
        $next = $at + 1;

        foreach ($spans as [$top, $bottom, $left, $right]) {
            if ($top === $at && $bottom === $at && $right > $left && isset($rows[$at + 1])) {
                for ($c = $left; $c <= $right && $c < $width; $c++) {
                    $names[$c] = mb_substr(($rows[$at + 1][$c] ?? '') !== '' ? $rows[$at + 1][$c] : $names[$left], 0, 40);
                }
                $next = $at + 2;
            }
        }

        // 重名列加序号，引用时才指得准
        $used = [];

        foreach ($names as $i => $name) {
            if ($name !== '' && isset($used[$name])) {
                $names[$i] = $name.'('.(++$used[$name]).')';
            } elseif ($name !== '') {
                $used[$name] = 1;
            }
        }

        return [$names, $next];
    }

    /**
     * @param  list<string>  $names
     * @param  list<list<string>>  $below
     */
    private static function looksLikeHeader(array $names, array $below, int $width): bool
    {
        $given = array_values(array_filter($names, static fn (string $v): bool => $v !== ''));

        if ($given === []) {
            return false;
        }

        // 表头不会是数字、日期、手机号
        foreach ($given as $name) {
            if (is_numeric($name) || TypeGuess::isDate($name)) {
                return false;
            }
        }

        if ($width > 1) {
            return $below !== [] || count($given) > 1;
        }

        // 只有一列：第一行可能就是数据（「综合部 / 生产部 / …」），名字像列名才算表头
        if (! TypeGuess::isColumnName($given[0])) {
            return false;
        }

        // 「技术部门 / 销售部门 / …」每一行都像列名，说明它们全是数据
        $alike = count(array_filter($below, static fn (array $row): bool => TypeGuess::isColumnName($row[0] ?? '')));

        return $below === [] || $alike / count($below) < 0.3;
    }

    // ---------- zip / xml ----------

    private function tempFile(string $bytes): ?string
    {
        if (! class_exists(ZipArchive::class) || ! class_exists(XMLReader::class)) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'aitbl');

        if ($path === false || file_put_contents($path, $bytes) === false) {
            return null;
        }

        return $path;
    }

    /** 边解压边落盘、边数字节：zip 自报的大小不可信 */
    private function inflateTo(ZipArchive $zip, string $name, int $limit): ?string
    {
        $stream = $zip->getStream($name);

        if ($stream === false) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'aixml');
        $out = $path === false ? false : fopen($path, 'wb');

        if ($out === false) {
            fclose($stream);

            return null;
        }

        $written = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, 65536);

            if ($chunk === false || $chunk === '') {
                break;
            }
            $written += strlen($chunk);
            $this->bytes += strlen($chunk);

            if ($written > $limit || $this->bytes > self::MAX_TOTAL_BYTES) {
                $this->truncated = true;

                break;
            }
            fwrite($out, $chunk);
        }

        fclose($out);
        fclose($stream);

        return $path;
    }

    private function smallEntry(ZipArchive $zip, string $name): string
    {
        $path = $this->inflateTo($zip, $name, 4 * 1024 * 1024);

        if ($path === null) {
            return '';
        }

        try {
            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** @param  callable(XMLReader): bool  $visit  返回 false 就停 */
    private function readXml(ZipArchive $zip, string $name, callable $visit): void
    {
        $path = $this->inflateTo($zip, $name, self::MAX_ENTRY_BYTES);

        if ($path === null) {
            return;
        }

        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader;

        try {
            // 不给 NOENT / DTDLOAD：实体不展开、外部 DTD 不读
            if (! @$reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
                return;
            }

            while (@$reader->read()) {
                // 正常的 Office 文件没有 DTD；带 DTD 的只可能是想玩实体膨胀
                if ($reader->nodeType === XMLReader::DOC_TYPE || ! $visit($reader)) {
                    break;
                }
            }
            $error = libxml_get_last_error();
            $this->broken = $this->broken || ($error !== false && $error->level === LIBXML_ERR_FATAL);
        } finally {
            @$reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            @unlink($path);
        }
    }

    private static function attr(string $attrs, string $name): string
    {
        return preg_match('/(?:^|\s)'.preg_quote($name, '/').'="([^"]*)"/', $attrs, $m) === 1
            ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8')
            : '';
    }

    /**
     * @param  array<int, string>  $sparse
     * @return list<string>
     */
    private static function dense(array $sparse): array
    {
        $row = array_fill(0, max(array_keys($sparse)) + 1, '');

        foreach ($sparse as $i => $value) {
            $row[$i] = $value;
        }

        return $row;
    }
}

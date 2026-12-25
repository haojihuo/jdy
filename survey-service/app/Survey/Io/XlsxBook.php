<?php

namespace App\Survey\Io;

use RuntimeException;
use ZipArchive;

/**
 * 多工作表 xlsx 写入器：行边写边落临时文件，不把整张表攒在内存里。纯 ZipArchive，不引大依赖。
 *
 * 单元格写法：null / '' = 空；int、float = 真数字；string = 文字（防公式、去非法字符、超长截断）；
 * ['v' => 值, 's' => 样式常量, 'link' => 网址]。日期用 self::date() / self::dateTime()。
 */
final class XlsxBook
{
    public const S_DEFAULT = 0;

    public const S_HEADER = 1;

    public const S_WRAP = 2;

    public const S_TEXT = 3;

    public const S_DATE = 4;

    public const S_DATETIME = 5;

    public const S_LINK = 6;

    public const S_HEADER_REQUIRED = 7;

    /** Excel 单格上限（按 UTF-16 计） */
    public const MAX_CELL = 32767;

    /** Excel 每张表的超链接上限是 65530，留点余量；超过的写成普通文字 */
    private const MAX_LINKS = 60000;

    /** @var list<array<string, mixed>> */
    private array $sheets = [];

    private int $cur = -1;

    private readonly string $tmp;

    public function __construct(private readonly string $path)
    {
        $this->tmp = $path.'.parts';
        if (! is_dir($this->tmp) && ! mkdir($this->tmp, 0770, true) && ! is_dir($this->tmp)) {
            throw new RuntimeException('无法创建导出临时目录');
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    /**
     * @param  array{widths?: list<float|int>, hidden_cols?: list<int>, text_cols?: int, freeze?: bool,
     *               lists?: array<int, list<string>>, auto?: bool}  $opt
     *               hidden_cols / lists 的下标从 0 起；text_cols = 前几列预设成「文本」格式
     */
    public function sheet(string $name, array $opt = []): self
    {
        $this->finishSheet();
        $i = count($this->sheets);
        $body = $this->tmp.'/b'.$i;
        $fh = fopen($body, 'wb');
        if ($fh === false) {
            throw new RuntimeException('无法写导出临时文件');
        }
        $base = mb_substr(trim((string) preg_replace('/[\\\\\/\?\*\[\]:\'\x00-\x1f]/u', ' ', $name)) ?: 'Sheet', 0, 31);
        $this->sheets[] = ['name' => $base, 'opt' => $opt, 'body' => $body, 'fh' => $fh, 'row' => 0, 'widths' => $opt['widths'] ?? [], 'links' => []];
        $this->cur = $i;

        return $this;
    }

    /** @param  list<mixed>  $cells */
    public function row(array $cells, int $style = self::S_DEFAULT): void
    {
        $s = &$this->sheets[$this->cur];
        $r = ++$s['row'];
        $xml = '<row r="'.$r.'">';
        $auto = (bool) ($s['opt']['auto'] ?? true);
        foreach (array_values($cells) as $i => $cell) {
            $st = $style;
            $link = null;
            if (is_array($cell)) {
                $st = (int) ($cell['s'] ?? $style);
                $link = $cell['link'] ?? null;
                $cell = $cell['v'] ?? null;
            }
            if ($auto && ! isset($s['opt']['widths'][$i])) {
                $len = $cell === null ? 0 : mb_strwidth(mb_substr((string) $cell, 0, 60));
                $s['widths'][$i] = max($s['widths'][$i] ?? 8, min(48, $len + 3));
            }
            if ($cell === null || $cell === '') {
                continue;
            }
            $ref = self::col($i).$r;
            if (is_int($cell) || (is_float($cell) && is_finite($cell))) {
                if (abs($cell) < 1e15) {
                    $xml .= '<c r="'.$ref.'"'.($st ? ' s="'.$st.'"' : '').'><v>'.json_encode($cell).'</v></c>';

                    continue;
                }
                $cell = is_int($cell) ? (string) $cell : sprintf('%.0f', $cell);
            }
            $text = self::safeText((string) $cell);
            if ($link !== null && count($s['links']) < self::MAX_LINKS) {
                $s['links'][] = [$ref, $link];
                $st = self::S_LINK;
            } elseif ($st === self::S_DEFAULT && (mb_strlen($text) > 40 || str_contains($text, "\n"))) {
                $st = self::S_WRAP;
            }
            $xml .= '<c r="'.$ref.'" t="inlineStr"'.($st ? ' s="'.$st.'"' : '').'><is><t xml:space="preserve">'.self::esc($text).'</t></is></c>';
        }
        if (fwrite($s['fh'], $xml.'</row>') === false) {
            throw new RuntimeException('写导出文件失败，磁盘可能已满');
        }
    }

    public function close(): void
    {
        $this->finishSheet();
        $zip = new ZipArchive;
        if ($zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建 xlsx');
        }
        $types = $rels = $names = '';
        $n = count($this->sheets);
        foreach ($this->sheets as $i => $s) {
            $k = $i + 1;
            $file = $this->tmp.'/s'.$k.'.xml';
            $this->assemble($s, $file);
            $zip->addFile($file, "xl/worksheets/sheet{$k}.xml");
            if ($s['links'] !== []) {
                $x = '';
                foreach ($s['links'] as $j => [, $url]) {
                    $x .= '<Relationship Id="rId'.($j + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="'.self::esc($url).'" TargetMode="External"/>';
                }
                $zip->addFromString("xl/worksheets/_rels/sheet{$k}.xml.rels", self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$x.'</Relationships>');
            }
            $types .= '<Override PartName="/xl/worksheets/sheet'.$k.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $rels .= '<Relationship Id="rId'.$k.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$k.'.xml"/>';
            $names .= '<sheet name="'.self::esc($s['name']).'" sheetId="'.$k.'" r:id="rId'.$k.'"/>';
        }
        $zip->addFromString('[Content_Types].xml', self::XML.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>');
        $zip->addFromString('_rels/.rels', self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', self::XML.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$names.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::XML.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels
            .'<Relationship Id="rId'.($n + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', self::styles());
        if (! $zip->close()) {
            throw new RuntimeException('写 xlsx 失败，磁盘可能已满');
        }
        $this->cleanup();
    }

    /** yyyy-mm-dd → 真日期单元格；不是日期就原样当文字 */
    public static function date(?string $s): mixed
    {
        return self::serial($s, false);
    }

    /** yyyy-mm-dd hh:mm[:ss] → 真日期时间单元格 */
    public static function dateTime(?string $s): mixed
    {
        return self::serial($s, true);
    }

    /** 防公式：= + - @ 制表符 回车 开头的前面加单引号；再截到 Excel 单格上限 */
    public static function safeText(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        if (preg_match('/^[=+\-@\t\r]/', $s) === 1) {
            $s = "'".$s;
        }
        if (strlen($s) > self::MAX_CELL && self::units($s) > self::MAX_CELL) {
            $tail = '…（超长已截断）';
            $s = mb_substr($s, 0, self::MAX_CELL - 20);
            while (self::units($s) > self::MAX_CELL - 20) {
                $s = mb_substr($s, 0, mb_strlen($s) - max(1, intdiv(self::units($s) - self::MAX_CELL + 20, 2)));
            }
            $s .= $tail;
        }

        return $s;
    }

    public static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    private static function units(string $s): int
    {
        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    private static function serial(?string $s, bool $time): mixed
    {
        if ($s === null || $s === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $s, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1901) {
            return $s;
        }
        $days = (int) round((gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) - gmmktime(0, 0, 0, 12, 30, 1899)) / 86400);
        if (! $time) {
            return ['v' => $days, 's' => self::S_DATE];
        }

        return ['v' => round($days + ((int) ($m[4] ?? 0) * 3600 + (int) ($m[5] ?? 0) * 60 + (int) ($m[6] ?? 0)) / 86400, 8), 's' => self::S_DATETIME];
    }

    private function finishSheet(): void
    {
        if ($this->cur >= 0 && is_resource($this->sheets[$this->cur]['fh'])) {
            fclose($this->sheets[$this->cur]['fh']);
        }
    }

    /** @param  array<string, mixed>  $s */
    private function assemble(array $s, string $file): void
    {
        $opt = $s['opt'];
        $out = fopen($file, 'wb');
        $in = fopen($s['body'], 'rb');
        if ($out === false || $in === false) {
            throw new RuntimeException('写导出文件失败');
        }
        $h = self::XML.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetViews><sheetView workbookViewId="0">';
        if ($opt['freeze'] ?? true) {
            $h .= '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>';
        }
        $h .= '</sheetView></sheetViews>';
        $widths = $s['widths'];
        if ($widths !== []) {
            ksort($widths);
            $h .= '<cols>';
            foreach ($widths as $i => $w) {
                $n = $i + 1;
                $h .= sprintf('<col min="%d" max="%d" width="%.1F"%s customWidth="1"%s/>', $n, $n, $w,
                    $i < (int) ($opt['text_cols'] ?? 0) ? ' style="'.self::S_TEXT.'"' : '', in_array($i, $opt['hidden_cols'] ?? [], true) ? ' hidden="1"' : '');
            }
            $h .= '</cols>';
        }
        fwrite($out, $h.'<sheetData>');
        stream_copy_to_stream($in, $out);
        fclose($in);
        $t = '</sheetData>';
        if (($opt['lists'] ?? []) !== []) {
            $t .= '<dataValidations count="'.count($opt['lists']).'">';
            foreach ($opt['lists'] as $i => $items) {
                $c = self::col($i);
                // 只提示、不强拦：showErrorMessage=0，填了别的由导入检查来报
                $t .= '<dataValidation type="list" allowBlank="1" showErrorMessage="0" sqref="'.$c.'2:'.$c.'501"><formula1>"'.self::esc(implode(',', $items)).'"</formula1></dataValidation>';
            }
            $t .= '</dataValidations>';
        }
        if ($s['links'] !== []) {
            fwrite($out, $t.'<hyperlinks>');
            $t = '';
            foreach ($s['links'] as $j => [$ref]) {
                $t .= '<hyperlink ref="'.$ref.'" r:id="rId'.($j + 1).'"/>';
            }
            $t .= '</hyperlinks>';
        }
        if (fwrite($out, $t.'</worksheet>') === false || ! fclose($out)) {
            throw new RuntimeException('写导出文件失败，磁盘可能已满');
        }
    }

    private static function esc(string $s): string
    {
        // XML 1.0 不允许的字符去掉；「_x0041_」这种写法 Excel 会当成转义，先转掉
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', str_replace("\r\n", "\n", $s)) ?? '';
        $s = preg_replace('/_(x[0-9A-Fa-f]{4}_)/', '_x005F_$1', $s) ?? $s;

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function styles(): string
    {
        $xf = fn (int $fmt, int $font, int $fill, bool $wrap = false) => '<xf numFmtId="'.$fmt.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"'
            .($wrap ? ' applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>' : '/>');

        return self::XML.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/><numFmt numFmtId="165" formatCode="yyyy\-mm\-dd\ hh:mm:ss"/></numFmts>'
            .'<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'<font><u/><sz val="11"/><color rgb="FF2563EB"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFB91C1C"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="8">'.$xf(0, 0, 0).$xf(0, 1, 2).$xf(0, 0, 0, true).$xf(49, 0, 0, true).$xf(164, 0, 0).$xf(165, 0, 0).$xf(0, 2, 0).$xf(0, 3, 2).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private function cleanup(): void
    {
        if (! is_dir($this->tmp)) {
            return;
        }
        $this->finishSheet();
        foreach (glob($this->tmp.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }
}

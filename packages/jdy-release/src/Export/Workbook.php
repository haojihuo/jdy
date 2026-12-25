<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

use RuntimeException;
use ZipArchive;

/**
 * 边写边落盘的 xlsx（多个工作表、首行加粗冻结）。10 万行也只占很少内存。
 *
 * 文字一律写成内联字符串：以 = + - @ 开头的也只是文字，另加 quotePrefix，客户点进单元格再回车也不会变成公式。
 */
final class Workbook
{
    private const CELL_MAX = 32000; // Excel 一格最多 32767 个字符

    /** @var list<array{name: string, file: string, h: resource, rows: int}> */
    private array $sheets = [];

    /** @var array<string, true> */
    private array $used = [];

    public function __construct(private readonly string $path) {}

    /** @param list<string> $header @return int 工作表编号 */
    public function sheet(string $name, array $header): int
    {
        $name = Names::clean(str_replace(['[', ']', "'"], '_', $name), '表', 24);
        $file = $this->path.'.s'.(count($this->sheets) + 1);
        $h = Fs::open($file, 'wb');
        Fs::write($h, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<cols><col min="1" max="'.max(1, count($header)).'" width="18" customWidth="1"/></cols><sheetData>');
        $this->sheets[] = ['name' => Names::unique($this->used, $name), 'file' => $file, 'h' => $h, 'rows' => 0];
        $i = count($this->sheets) - 1;
        $this->put($i, $header, true);

        return $i;
    }

    /** @param list<string|int|float|bool|null> $cells */
    public function row(int $sheet, array $cells): void
    {
        $this->put($sheet, $cells, false);
    }

    /** 数据行数（不算表头） */
    public function rows(int $sheet): int
    {
        return $this->sheets[$sheet]['rows'] - 1;
    }

    public function close(): void
    {
        if ($this->sheets === []) {
            $this->sheet('空', ['没有数据']);
        }
        $types = $list = $rels = '';
        foreach ($this->sheets as $i => $s) {
            Fs::write($s['h'], '</sheetData></worksheet>');
            Fs::close($s['h']);
            $n = $i + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $list .= '<sheet name="'.self::esc($s['name']).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        }
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $ns = 'http://schemas.openxmlformats.org/';
        $zip = new ZipArchive;
        if ($zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('export: xlsx open failed');
        }
        $zip->addFromString('[Content_Types].xml', $x.'<Types xmlns="'.$ns.'package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$types.'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', $x.'<Relationships xmlns="'.$ns.'package/2006/relationships"><Relationship Id="rId1" Type="'.$ns.'officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $x.'<workbook xmlns="'.$ns.'spreadsheetml/2006/main" xmlns:r="'.$ns.'officeDocument/2006/relationships"><sheets>'.$list.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $x.'<Relationships xmlns="'.$ns.'package/2006/relationships">'.$rels
            .'<Relationship Id="rId'.(count($this->sheets) + 1).'" Type="'.$ns.'officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', $x.'<styleSheet xmlns="'.$ns.'spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" quotePrefix="1" applyNumberFormat="1"/></cellXfs></styleSheet>');
        foreach ($this->sheets as $i => $s) {
            $zip->addFile($s['file'], 'xl/worksheets/sheet'.($i + 1).'.xml');
        }
        if (! $zip->close()) {
            throw new RuntimeException('export: xlsx close failed');
        }
        foreach ($this->sheets as $s) {
            @unlink($s['file']);
        }
        $this->sheets = [];
    }

    /** @param list<string|int|float|bool|null> $cells */
    private function put(int $sheet, array $cells, bool $header): void
    {
        $r = ++$this->sheets[$sheet]['rows'];
        $xml = '<row r="'.$r.'">';
        foreach (array_values($cells) as $i => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ref = self::col($i).$r;
            if (! $header && (is_int($v) && abs($v) < 1e15 || is_float($v) && is_finite($v))) {
                $xml .= '<c r="'.$ref.'"><v>'.json_encode($v).'</v></c>';

                continue;
            }
            $s = is_bool($v) ? ($v ? '是' : '否') : (string) $v;
            if (mb_strlen($s) > self::CELL_MAX) {
                $s = mb_substr($s, 0, self::CELL_MAX).'……（太长，全文在「原始数据」里）';
            }
            $style = $header ? ' s="1"' : (preg_match('/^[=+\-@\t\r]/', $s) === 1 ? ' s="2"' : '');
            $xml .= '<c r="'.$ref.'" t="inlineStr"'.$style.'><is><t xml:space="preserve">'.self::esc($s).'</t></is></c>';
        }
        Fs::write($this->sheets[$sheet]['h'], $xml.'</row>');
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private static function esc(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/', '', mb_scrub($s, 'UTF-8'));

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

<?php

namespace Tests\Support;

use ZipArchive;

/** 在内存里拼一个够真实的 xlsx：有 rels、共享字符串、日期样式、合并单元格、隐藏表，空单元格不写 */
trait MakesSpreadsheets
{
    /**
     * @param  array<string, list<list<mixed>>>  $sheets  单元格：null = 空，['date', 45000] = 日期序列号
     * @param  array<string, list<string>>  $merges
     * @param  list<string>  $hidden
     */
    protected function xlsx(array $sheets, array $merges = [], array $hidden = []): string
    {
        $strings = [];
        $files = [];
        $list = '';
        $rels = '';
        $n = 0;

        foreach ($sheets as $name => $rows) {
            $n++;
            // 文件序号故意和工作表顺序反着来：只有照 rels 对应才读得对
            $file = 'sheet'.(count($sheets) - $n + 1).'.xml';
            $list .= '<sheet name="'.htmlspecialchars((string) $name, ENT_XML1).'" sheetId="'.$n.'"'.(in_array($name, $hidden, true) ? ' state="hidden"' : '').' r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/'.$file.'"/>';
            $xml = '';

            foreach ($rows as $r => $row) {
                $cells = '';

                foreach ($row as $c => $value) {
                    $ref = chr(65 + $c).($r + 1);

                    if ($value === null) {
                        continue;
                    }
                    if (is_array($value)) {
                        $cells .= '<c r="'.$ref.'" s="1"><v>'.$value[1].'</v></c>';
                    } elseif (is_string($value)) {
                        $strings[$value] ??= count($strings);
                        $cells .= '<c r="'.$ref.'" t="s"><v>'.$strings[$value].'</v></c>';
                    } else {
                        $cells .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                    }
                }
                $xml .= '<row r="'.($r + 1).'">'.$cells.'</row>';
            }

            $merge = implode('', array_map(static fn (string $m): string => '<mergeCell ref="'.$m.'"/>', $merges[$name] ?? []));
            $files['xl/worksheets/'.$file] = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData>'.($merge !== '' ? '<mergeCells>'.$merge.'</mergeCells>' : '').'</worksheet>';
        }

        $files['xl/workbook.xml'] = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$list.'</sheets></workbook>';
        $files['xl/_rels/workbook.xml.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>';
        $files['xl/styles.xml'] = '<styleSheet><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>';
        $files['xl/sharedStrings.xml'] = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.implode('', array_map(
            static fn ($s): string => '<si><t>'.htmlspecialchars((string) $s, ENT_XML1).'</t><rPh sb="0" eb="1"><t>pin</t></rPh></si>', array_keys($strings),
        )).'</sst>';

        return $this->zip($files);
    }

    /** @param  array<string, string>  $files */
    protected function zip(array $files): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'tst');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}

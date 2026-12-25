<?php

namespace Tests\Unit;

use App\Survey\Io\XlsxBook;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class XlsxBookTest extends TestCase
{
    public function test_formula_guard_covers_all_leading_characters(): void
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", "\r=1"] as $s) {
            $this->assertSame("'".$s, XlsxBook::safeText($s));
        }
        $this->assertSame('正常 = 文字', XlsxBook::safeText('正常 = 文字'));
    }

    public function test_long_text_is_cut_to_excel_limit_and_marked(): void
    {
        foreach ([str_repeat('长', 40000), str_repeat('😀', 20000), '='.str_repeat('a', 32767)] as $s) {
            $out = XlsxBook::safeText($s);
            $this->assertLessThanOrEqual(XlsxBook::MAX_CELL, strlen(mb_convert_encoding($out, 'UTF-16LE', 'UTF-8')) / 2);
            $this->assertStringEndsWith('（超长已截断）', $out);
            $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        }
        $this->assertSame(str_repeat('a', 32767), XlsxBook::safeText(str_repeat('a', 32767)));
    }

    public function test_numbers_dates_links_and_parts(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xb');
        $b = new XlsxBook($path);
        $b->sheet('答卷[1]/x');
        $b->row(['a', 'b'], XlsxBook::S_HEADER);
        $b->row([1.5, 42, XlsxBook::date('2026-12-24'), XlsxBook::dateTime('2026-12-24 12:00:00'), XlsxBook::date('不是日期'), ['v' => '图&.png', 'link' => 'https://a.test/?x=1&y=2']]);
        $b->sheet('二');
        $b->row(["\x01坏\x0b字符", '_x0041_']);
        $b->close();
        $z = new ZipArchive;
        $this->assertTrue($z->open($path));
        $s = $z->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<c r="A2"><v>1.5</v></c><c r="B2"><v>42</v></c><c r="C2" s="4"><v>46380</v></c><c r="D2" s="5"><v>46380.5</v></c>', $s);
        $this->assertStringContainsString('不是日期', $s);
        $this->assertStringContainsString('Target="https://a.test/?x=1&amp;y=2"', $z->getFromName('xl/worksheets/_rels/sheet1.xml.rels'));
        $this->assertStringContainsString('name="答卷 1  x"', $z->getFromName('xl/workbook.xml'));
        $two = $z->getFromName('xl/worksheets/sheet2.xml');
        $this->assertStringContainsString('坏字符', $two);
        $this->assertStringContainsString('_x005F_x0041_', $two);
        for ($i = 0; $i < $z->numFiles; $i++) {
            $this->assertNotFalse(simplexml_load_string($z->getFromIndex($i)), $z->getNameIndex($i));
        }
        $z->close();
        $this->assertDirectoryDoesNotExist($path.'.parts');
        unlink($path);
    }
}

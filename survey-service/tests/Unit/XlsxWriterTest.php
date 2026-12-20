<?php

namespace Tests\Unit;

use App\Survey\XlsxWriter;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class XlsxWriterTest extends TestCase
{
    public function test_writes_valid_package(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        XlsxWriter::write($path, '答卷', ['序号', '姓名', '备注'], [
            [1, '张三', "多行\n内容 <b>&"],
            [2, '=1+1', null],
        ]);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertNotFalse($zip->getFromName('[Content_Types].xml'));
        $this->assertNotFalse($zip->getFromName('xl/workbook.xml'));
        $this->assertStringContainsString('张三', $sheet);
        $this->assertStringContainsString('&lt;b&gt;&amp;', $sheet);
        $this->assertStringContainsString('&apos;=1+1', $sheet, '公式注入要加前导引号');
        $this->assertStringContainsString('<c r="A2"><v>1</v></c>', $sheet);
        $this->assertSame(0, substr_count($sheet, '<c r="C3"'), '空单元格不输出');
        $zip->close();
        unlink($path);
    }
}

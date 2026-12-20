<?php

namespace Tests\Unit\Jdy2Io;

use App\Jdy2Io\ExportService;
use App\Jdy2Io\FieldCatalog;
use App\Jdy2Io\IoContext;
use App\Jdy2Io\SelectDataMatcher;
use App\Jdy2Io\ValueConverter;
use PHPUnit\Framework\TestCase;

/** jdy2 overlay（第四波 Z1）：导入值转换、字段清单、导出文件名（纯函数，不碰库）。 */
class ValueConverterTest extends TestCase
{
    private function conv(int $max = 5000): ValueConverter
    {
        return new ValueConverter(null, null, $max);
    }

    public function test_text_and_length(): void
    {
        $f = ['id' => 'a', 'code' => 'a', 'type' => 'input_text', 'label' => 'A'];
        $this->assertSame(['abc', null, false], $this->conv()->convert($f, 'abc'));
        $this->assertSame(['12', null, false], $this->conv()->convert($f, 12.0));
        $this->assertSame([null, null, true], $this->conv()->convert($f, '   '));
        $this->assertSame([null, null, true], $this->conv()->convert($f, null));
        [, $err] = $this->conv(10)->convert($f, str_repeat('x', 11));
        $this->assertNotNull($err);
        [$v] = $this->conv()->convert($f, "a\0b");
        $this->assertSame('ab', $v);
        // 公式样式的文字原样存（导出时再加引号）
        $this->assertSame(['=1+1', null, false], $this->conv()->convert($f, '=1+1'));
    }

    public function test_numbers(): void
    {
        $f = ['id' => 'n', 'code' => 'n', 'type' => 'number', 'label' => 'N'];
        $this->assertSame(1234.5, $this->conv()->convert($f, '1,234.5')[0]);
        $this->assertSame(12.0, (float) $this->conv()->convert($f, '１２')[0]);
        $this->assertEqualsWithDelta(0.5, (float) $this->conv()->convert($f, '50%')[0], 1e-9);
        $this->assertSame(-3.0, (float) $this->conv()->convert($f, -3)[0]);
        $this->assertNotNull($this->conv()->convert($f, 'abc')[1]);
        $this->assertNotNull($this->conv()->convert($f, '1234567890123456789')[1]);
        $this->assertNotNull($this->conv()->convert($f, '=1+1')[1]);
    }

    public function test_dates(): void
    {
        $f = ['id' => 'd', 'code' => 'd', 'type' => 'date_time', 'label' => 'D', 'specialSettings' => ['dateFormat' => 'YYYY-MM-DD']];
        $this->assertSame('2024-03-05', $this->conv()->convert($f, '2024/3/5')[0]);
        $this->assertSame('2024-03-05', $this->conv()->convert($f, '2024年3月5日')[0]);
        $this->assertSame('2024-03-05', $this->conv()->convert($f, '20240305')[0]);
        $this->assertSame('2024-03-05', $this->conv()->convert($f, 45356)[0]); // Excel 序列号
        $this->assertNotNull($this->conv()->convert($f, '2024-02-30')[1]);
        $this->assertNotNull($this->conv()->convert($f, '明天')[1]);
        $range = ['id' => 'r', 'code' => 'r', 'type' => 'date_range', 'label' => 'R', 'specialSettings' => ['dateFormat' => 'YYYY-MM-DD']];
        $this->assertSame(['2024-01-01', '2024-01-31'], $this->conv()->convert($range, '2024-01-01 ~ 2024-01-31')[0]);
    }

    public function test_options(): void
    {
        $radio = ['id' => 's', 'code' => 's', 'type' => 'radio', 'label' => 'S',
            'specialSettings' => ['options' => [['label' => '跟进', 'value' => 'v1'], ['label' => '关闭', 'value' => 'v2']]]];
        $this->assertSame('v1', $this->conv()->convert($radio, '跟进')[0]);
        $this->assertNotNull($this->conv()->convert($radio, '不存在')[1]);
        $multi = ['id' => 'm', 'code' => 'm', 'type' => 'checkbox', 'label' => 'M',
            'specialSettings' => ['options' => [['label' => '甲'], ['label' => '乙'], ['label' => '丙']]]];
        $this->assertSame(['甲', '丙'], $this->conv()->convert($multi, '甲、丙')[0]);
        $this->assertSame(['甲', '乙'], $this->conv()->convert($multi, '甲；乙')[0]);
        $this->assertNotNull($this->conv()->convert($multi, '甲,丁')[1]);
    }

    public function test_catalog_marks_unimportable_fields(): void
    {
        $cat = new FieldCatalog([
            ['id' => 'a', 'code' => 'name', 'type' => 'input_text', 'label' => '名称', 'required' => true],
            ['id' => 'b', 'code' => 'sn', 'type' => 'serial_number', 'label' => '编号'],
            ['id' => 'c', 'code' => 'ro', 'type' => 'input_text', 'label' => '只读', 'readonly' => true],
            ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
            ['id' => 'd', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
            ['id' => 'e', 'code' => 'name2', 'type' => 'input_text', 'label' => '名称'],
        ]);
        $by = [];
        foreach ($cat->describe() as $d) {
            $by[$d['code']] = $d;
        }
        $this->assertTrue($by['name']['importable']);
        $this->assertTrue($by['name']['dedupe']);
        $this->assertSame('名称（name）', $by['name']['header']);
        $this->assertFalse($by['sn']['importable']);
        $this->assertFalse($by['ro']['importable']);
        $this->assertFalse($by['lines']['importable']);
        $this->assertArrayNotHasKey('price', $by);
        $this->assertNull($cat->importable('price'));
        $this->assertFalse($cat->dedupeAllowed('lines'));
    }

    public function test_export_file_base_is_sanitized(): void
    {
        $this->assertSame('客户表', ExportService::safeFileBase('../客户/表'));
        $this->assertSame('cmd', ExportService::safeFileBase('=cmd'));
        $this->assertSame('表单数据', ExportService::safeFileBase('<>:"|?*'));
        $this->assertSame('ab', ExportService::safeFileBase("a\r\nb"));
        $this->assertLessThanOrEqual(60, mb_strlen(ExportService::safeFileBase(str_repeat('长', 200))));
        $this->assertStringNotContainsString('机密客户', ExportService::filterSummary(['keyword' => '机密客户']));
    }

    /** FD8 F-01：选择数据匹配也要回 [值, 错误, 是否空] 三元素，ImportService::prepare() 按三元素解构 */
    public function test_select_data_result_has_three_elements(): void
    {
        $f = ['id' => 'sd', 'code' => 'sd', 'type' => 'select_data', 'label' => '关联产品', 'specialSettings' => []];
        $conv = new ValueConverter(null, new SelectDataMatcher(new IoContext), 5000);
        $r = $conv->convert($f, 'E2E-螺丝');
        $this->assertCount(3, $r);
        [$v, $err, $empty] = $r;
        $this->assertNull($v);
        $this->assertStringContainsString('还没有配置关联的表单', (string) $err);
        $this->assertFalse($empty);
        // 空单元格仍按空处理，不去查库
        $this->assertSame([null, null, true], $conv->convert($f, '  '));
    }
}

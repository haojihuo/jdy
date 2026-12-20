<?php

namespace Tests\Unit\Requirements;

use App\Domain\Requirements\TableExtractor;
use PHPUnit\Framework\TestCase;
use Tests\Support\MakesSpreadsheets;

class TableExtractorTest extends TestCase
{
    use MakesSpreadsheets;

    private function columns(array $data, int $sheet = 0): array
    {
        return array_column($data['sheets'][$sheet]['columns'], null, 'name');
    }

    /** 打不开的坏文件也不能把用户的内容留在临时目录里 */
    public function test_broken_files_leave_nothing_in_the_temp_dir(): void
    {
        $before = glob(sys_get_temp_dir().'/aitbl*');

        foreach (['xlsx', 'docx'] as $ext) {
            $this->assertSame([], (new TableExtractor)->extract(str_repeat('不是压缩包', 50), $ext)['sheets']);
        }

        $this->assertSame($before, glob(sys_get_temp_dir().'/aitbl*'));
    }

    public function test_every_row_is_read_and_empty_cells_do_not_shift_columns(): void
    {
        $rows = [['编号', '备注', '部门名称']];

        for ($i = 1; $i <= 300; $i++) {
            // 「备注」列几乎全空：以前按出现顺序数列，部门会串到备注里
            $rows[] = ['A'.$i, null, '部门'.($i % 18 + 1)];
        }

        $data = (new TableExtractor)->extract($this->xlsx(['人员' => $rows]), 'xlsx');
        $columns = $this->columns($data);

        $this->assertSame('人员', $data['sheets'][0]['name']);
        $this->assertSame(300, $data['sheets'][0]['row_count']);
        $this->assertSame(18, $columns['部门名称']['distinct_count']);
        $this->assertSame('部门2', $columns['部门名称']['distinct'][0]);
        $this->assertSame(300, $columns['编号']['distinct_count']);
        $this->assertSame(0, $columns['备注']['distinct_count']);
    }

    public function test_title_rows_merged_cells_two_level_headers_and_hidden_sheets(): void
    {
        $data = (new TableExtractor)->extract($this->xlsx([
            '花名册' => [['2026 年员工花名册'], ['部门', '人员', null], [null, '姓名', '电话'], ['生产部', '张三', '13800000001'], [null, '李四', '13800000002'], ['质检部', '王五', '13800000003']],
            '草稿' => [['作废部门'], ['x']],
        ], merges: ['花名册' => ['A1:C1', 'B2:C2', 'A4:A5']], hidden: ['草稿']), 'xlsx');

        $this->assertCount(1, $data['sheets']);
        $columns = $this->columns($data);
        $this->assertSame(['部门', '姓名', '电话'], array_keys($columns));
        $this->assertSame(['生产部', '质检部'], $columns['部门']['distinct']);
        $this->assertSame(3, $columns['部门']['filled']);
        $this->assertSame('phone', $columns['电话']['type_guess']);
    }

    public function test_dates_numbers_and_type_guesses(): void
    {
        $rows = [['入职日期', '金额', '状态', '说明']];

        for ($i = 0; $i < 12; $i++) {
            $rows[] = [['date', 45000 + $i], 1200.5 + $i, $i % 2 ? '在用' : '停用', '第'.$i.'条'];
        }

        $columns = $this->columns((new TableExtractor)->extract($this->xlsx(['S' => $rows]), 'xlsx'));
        $this->assertSame('2023-03-15', $columns['入职日期']['distinct'][0]);
        $this->assertSame(['date', 'money', 'enum', 'text'], array_column($columns, 'type_guess'));
        $this->assertSame('1200.5', $columns['金额']['distinct'][0]);
    }

    public function test_csv_encodings_and_delimiters(): void
    {
        $text = "部门,人数\n生产部,10\n\"研发, 一部\",5\n";

        foreach ([$text, "\xEF\xBB\xBF".$text, mb_convert_encoding($text, 'GB18030', 'UTF-8'), "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')] as $bytes) {
            $this->assertSame(['生产部', '研发, 一部'], $this->columns((new TableExtractor)->extract($bytes, 'csv'))['部门']['distinct']);
        }

        $this->assertSame(['a', 'b'], $this->columns((new TableExtractor)->extract("类型;值\na;1\nb;2", 'csv'))['类型']['distinct']);
        // 乱码不抛错
        $this->assertIsArray((new TableExtractor)->extract(random_bytes(3000), 'csv')['sheets']);
    }

    public function test_text_markdown_lists_and_plain_lists(): void
    {
        $x = new TableExtractor;
        $this->assertSame(['生产部', '质检部'], $this->columns($x->extract("# 部门\n\n| 部门 | 人数 |\n|---|:-:|\n| 生产部 | 3 |\n| **质检部** | 4 |\n", 'md'))['部门']['distinct']);
        $this->assertSame(['生产部', '质检部'], $this->columns($x->extract("部门\t人数\n生产部\t3\n质检部\t4", 'txt'))['部门']['distinct']);
        $this->assertSame(['综合部', '生产部', '财务部'], $this->columns($x->extract('部门：综合部、生产部、财务部等。', 'txt'))['部门']['distinct']);
        $this->assertSame(['综合部', '生产部', '财务部'], $this->columns($x->extract("综合部\n生产部\n财务部", 'txt'))['名称']['distinct']);
        // 普通文章不是表格
        $this->assertSame([], $x->extract("我们想做一个系统，管理设备。\n设备每月要巡检一次，有问题要报修。", 'txt')['sheets']);
    }

    public function test_docx_tables(): void
    {
        $cell = static fn (string $t, string $p = ''): string => "<w:tc><w:tcPr>{$p}</w:tcPr><w:p><w:r><w:t>{$t}</w:t></w:r></w:p></w:tc>";
        $doc = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>岗位表</w:t></w:r></w:p><w:tbl>'
            .'<w:tr>'.$cell('部门').$cell('岗位').'</w:tr>'
            .'<w:tr>'.$cell('生产部', '<w:vMerge w:val="restart"/>').$cell('操作工').'</w:tr>'
            .'<w:tr>'.$cell('', '<w:vMerge/>').$cell('班长').'</w:tr>'
            .'</w:tbl></w:body></w:document>';
        $data = (new TableExtractor)->extract($this->zip(['word/document.xml' => $doc]), 'docx');

        $this->assertSame('岗位表', $data['sheets'][0]['name']);
        $this->assertSame(['操作工', '班长'], $this->columns($data)['岗位']['distinct']);
        $this->assertSame(2, $this->columns($data)['部门']['filled']);
    }

    public function test_more_than_a_thousand_distinct_values_keep_the_count(): void
    {
        $csv = "物料名称,类别\n".implode("\n", array_map(static fn (int $i): string => "物料{$i},类".($i % 5), range(1, 1500)));
        $columns = $this->columns((new TableExtractor)->extract($csv, 'csv'));

        $this->assertCount(1000, $columns['物料名称']['distinct']);
        $this->assertSame(1500, $columns['物料名称']['distinct_count']);
        $this->assertSame('enum', $columns['类别']['type_guess']);
    }

    public function test_formulas_never_become_values(): void
    {
        $columns = $this->columns((new TableExtractor)->extract("类型,x\n\"=HYPERLINK(\"\"http://evil\"\",\"\"a\"\")\",1\n@SUM(A1),2\n+cmd|' /C calc'!A0,3\n正常,4\n-5℃,5\n+86,6\n", 'csv'));
        $this->assertSame(['正常', '-5℃', '+86'], $columns['类型']['distinct']);

        // xlsx：只取算好的结果，不看公式
        $sheet = '<worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>名称</t></is></c><c r="B1" t="inlineStr"><is><t>数</t></is></c></row>'
            .'<row r="2"><c r="A2" t="str"><f>CONCAT("甲","乙")</f><v>甲乙</v></c><c r="B2"><f>1+1</f></c></row></sheetData></worksheet>';
        $columns = $this->columns((new TableExtractor)->extract($this->zip(['xl/workbook.xml' => '<workbook><sheets><sheet name="S" sheetId="1"/></sheets></workbook>', 'xl/worksheets/sheet1.xml' => $sheet]), 'xlsx'));
        $this->assertSame(['甲乙'], $columns['名称']['distinct']);
    }

    public function test_bombs_entities_and_broken_files_are_contained(): void
    {
        $x = new TableExtractor;
        $before = memory_get_usage();
        $started = microtime(true);

        // 100 MB 的单元格内容，压缩后几百 KB
        $bomb = $this->zip([
            'xl/workbook.xml' => '<workbook><sheets><sheet name="S" sheetId="1"/></sheets></workbook>',
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>'.str_repeat('A', 100 * 1024 * 1024),
        ]);
        $data = $x->extract($bomb, 'xlsx');
        $this->assertIsArray($data['sheets']);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_usage() - $before - strlen($bomb));

        // 列号造假（XFD 之后）、行数造假
        $sheet = '<worksheet><sheetData><row r="999999999"><c r="ZZZZZZZZ1"><v>1</v></c><c r="A1"><v>2</v></c></row></sheetData></worksheet>';
        $this->assertIsArray($x->extract($this->zip(['xl/workbook.xml' => '<workbook><sheets><sheet name="S" sheetId="1"/></sheets></workbook>', 'xl/worksheets/sheet1.xml' => $sheet]), 'xlsx')['sheets']);

        // 实体膨胀 / 外部实体：带 DTD 的一律不读
        $xxe = '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]><worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>&x;</t></is></c></row></sheetData></worksheet>';
        $data = $x->extract($this->zip(['xl/workbook.xml' => '<workbook><sheets><sheet name="S" sheetId="1"/></sheets></workbook>', 'xl/worksheets/sheet1.xml' => $xxe]), 'xlsx');
        $this->assertStringNotContainsString('root:', (string) json_encode($data));

        foreach (['', 'PK', random_bytes(500), substr($bomb, 0, 2000)] as $bytes) {
            $this->assertSame([], $x->extract($bytes, 'xlsx')['sheets']);
        }
        $this->assertLessThan(20, microtime(true) - $started);
        $this->assertSame([], glob(sys_get_temp_dir().'/aixml*') ?: []);
    }
}

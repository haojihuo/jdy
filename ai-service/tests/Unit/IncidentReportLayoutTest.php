<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use PHPUnit\Framework\TestCase;

/**
 * 事故事件报告（带封面）的版式契约。
 *
 * 封面靠「行高加起来正好一页」来分页：前端按行高累加、放不下才换页，没有
 * 手动分页符。所以封面行高之和必须落在一页可用高度之内、又要大到下一行放不下，
 * 这两个数一旦漂了，封面要么被正文顶上来、要么空出半页。
 */
class IncidentReportLayoutTest extends TestCase
{
    private const MM = 96 / 25.4;

    /** 封面最后一行（4mm 缓冲行）的下标，从 0 起 */
    private const COVER_LAST_ROW = 15;

    private function pattern(): array
    {
        $pack = json_decode((string) file_get_contents(__DIR__.'/../../resources/experts/safety_production.json'), true);

        foreach ($pack['print_templates'] as $template) {
            if ($template['code'] === 'incident_report') {
                return $template;
            }
        }

        $this->fail('知识包里没有 incident_report 版式');
    }

    /** 会话 3 里「事故事件报告」真实生成出来的那套字段（含伤亡人员明细子表） */
    private function fields(bool $withSubform = true): array
    {
        $f = static fn (string $code, string $label, string $type, ?string $parent = null): array => [
            'id' => 'fld_'.$code, 'code' => $code, 'label' => $label, 'type' => $type, 'parentId' => $parent,
        ];

        $fields = [
            $f('report_no', '报告编号', 'serial_number'),
            $f('incident_type', '事件类型', 'select'),
            $f('accident_level', '事故等级', 'select'),
            $f('happen_time', '发生时间', 'date_time'),
            $f('report_time', '上报时间', 'date_time'),
            $f('report_delay_hours', '上报时效(小时)', 'number'),
            $f('location', '发生地点', 'input_text'),
            $f('involved_dept', '涉事部门', 'department_picker'),
            $f('reporter', '报告人', 'member_picker'),
            $f('main_leader', '企业主要负责人', 'member_picker'),
            $f('safety_manager', '安全管理员', 'member_picker'),
            $f('casualty_count', '伤亡人数', 'number'),
            $f('injury_count', '受伤人数', 'number'),
            $f('direct_loss', '直接经济损失(元)', 'number'),
            $f('is_above_threshold', '是否达上报标准', 'radio'),
            $f('report_to_gov', '是否上报政府部门', 'radio'),
            $f('equipment_name', '设备名称', 'input_text'),
            $f('equipment_no', '设备编号', 'input_text'),
            $f('permit_no', '作业票编号', 'input_text'),
            $f('process_desc', '事故经过', 'textarea'),
            $f('emergency_action', '已采取的应急措施', 'textarea'),
            $f('photos', '现场照片', 'image_upload'),
            $f('attachments', '相关附件', 'attachment'),
        ];

        if ($withSubform) {
            $fields[] = $f('casualty_detail', '伤亡人员明细', 'subform');
            $fields[] = $f('person_name', '姓名', 'input_text', 'fld_casualty_detail');
            $fields[] = $f('person_dept', '所属部门', 'department_picker', 'fld_casualty_detail');
            $fields[] = $f('injury_type', '伤害类型', 'select', 'fld_casualty_detail');
            $fields[] = $f('injury_part', '受伤部位', 'input_text', 'fld_casualty_detail');
            $fields[] = $f('medical_status', '救治情况', 'input_text', 'fld_casualty_detail');
        }

        return $fields;
    }

    private function build(bool $withSubform = true): array
    {
        return (new PrintTemplateBuilder)->build($this->pattern(), [], $this->fields($withSubform), '事故事件报告');
    }

    private function bindings(array $data): array
    {
        $codes = [];

        foreach ($data['cells'] as $row) {
            foreach ($row as $cell) {
                if (($cell['binding']['type'] ?? null) === 'field') {
                    $codes[] = $cell['binding']['fieldCode'];
                }
            }
        }

        return $codes;
    }

    public function test_the_cover_fills_exactly_one_portrait_page(): void
    {
        $data = $this->build()['data'];

        $this->assertSame('A4', $data['paper']['type']);
        $this->assertSame('portrait', $data['paper']['orientation']);
        $this->assertSame(['top' => 18, 'bottom' => 18, 'left' => 18, 'right' => 18], $data['paper']['margins']);
        $this->assertSame(657, array_sum($data['colWidths']), '六列合计 174mm，正好是 A4 竖版扣掉 18mm 页边距的宽度');

        // 前端的一页可用高度 = 纸高 − 上下边距 − 页眉高度
        $pageContent = (297 - 18 - 18 - $data['pageHeader']['height']) * self::MM;
        $cover = array_sum(array_slice($data['rowHeights'], 0, self::COVER_LAST_ROW + 1));
        $firstBodyRow = $data['rowHeights'][self::COVER_LAST_ROW + 1];

        $this->assertLessThanOrEqual($pageContent, $cover, '封面行高之和超过一页，最后几行会被挤到第二页');
        $this->assertGreaterThan($pageContent, $cover + $firstBodyRow, '封面没填满，正文第一节会被拉到封面上');
        $this->assertSame('一、基本信息', $data['cells'][self::COVER_LAST_ROW + 1][0]['value']);
    }

    public function test_the_cover_reads_like_a_report_cover(): void
    {
        $data = $this->build()['data'];
        $cells = $data['cells'];

        $this->assertSame('报告编号：{{报告编号}}', $cells[0][3]['value']);
        $this->assertSame(['top' => false, 'right' => false, 'bottom' => true, 'left' => false], $cells[0][3]['style']['border']);

        $title = $cells[3][0];
        $this->assertSame('事故事件报告', $title['value']);
        $this->assertSame(36, $title['style']['fontSize']);
        $this->assertTrue($title['style']['bold']);
        $this->assertSame(['rows' => 1, 'cols' => 6], $title['merge']);
        $this->assertFalse($title['style']['border']['bottom'], '封面不画表格线');

        $this->assertSame('{{事件类型}}　·　{{事故等级}}', $cells[5][0]['value']);
        $this->assertSame('#b91c1c', $cells[5][0]['style']['color']);

        // 摘要区：标签右对齐、值绑字段且只有下划线
        $this->assertSame('发生时间：', $cells[7][1]['value']);
        $this->assertSame('right', $cells[7][1]['style']['align']);
        $this->assertSame('happen_time', $cells[7][3]['binding']['fieldCode']);
        $this->assertSame(['top' => false, 'right' => false, 'bottom' => true, 'left' => false], $cells[7][3]['style']['border']);
        $this->assertSame('main_leader', $cells[12][3]['binding']['fieldCode']);
    }

    public function test_continuation_pages_carry_a_header_but_the_cover_does_not(): void
    {
        $data = $this->build()['data'];
        $header = $data['pageHeader'];

        $this->assertTrue($header['enabled']);
        $this->assertTrue($header['excludeFirstPage']);
        $this->assertSame(10, $header['height']);
        $this->assertSame([1, 1, 1], $header['colWidths']);
        $this->assertSame('事故事件报告', $header['cells'][0][0]['value']);
        $this->assertSame('left', $header['cells'][0][0]['style']['align']);
        $this->assertSame('报告编号：{{报告编号}}', $header['cells'][0][2]['value']);
        $this->assertSame('right', $header['cells'][0][2]['style']['align']);
        $this->assertArrayNotHasKey('pageFooter', $data, '页码由预览自带，不再叠一个页脚');
    }

    public function test_the_body_binds_every_section_and_the_casualty_table(): void
    {
        $outcome = $this->build();
        $data = $outcome['data'];
        $codes = $this->bindings($data);

        foreach (['report_no', 'incident_type', 'accident_level', 'happen_time', 'report_time', 'report_delay_hours',
            'location', 'involved_dept', 'reporter', 'safety_manager', 'main_leader', 'equipment_name', 'equipment_no',
            'permit_no', 'casualty_count', 'injury_count', 'direct_loss', 'is_above_threshold', 'report_to_gov',
            'process_desc', 'emergency_action', 'photos', 'attachments'] as $code) {
            $this->assertContains($code, $codes, "正文没有绑上 {$code}");
        }

        // 字段都对上了，不该有「槽位没对上」的提示
        $this->assertSame([], array_filter($outcome['notes'], static fn (array $n): bool => $n['code'] === 'print.slot_unmapped'));

        // 伤亡人员明细：标题行 + 铺满页宽的子表区段
        $region = $data['subformRegions'][0];
        $this->assertSame('casualty_detail', $region['tables'][0]['subformFieldCode']);
        $this->assertTrue($region['fillPaperWidth']);
        $this->assertSame(['姓名', '所属部门', '伤害类型', '受伤部位', '救治情况'], array_column($region['cells'][0], 'value'));
        $this->assertSame('伤亡人员明细', $data['cells'][$region['anchorRow'] - 1][0]['value']);

        // 照片格多图横排
        foreach ($data['cells'] as $row) {
            foreach ($row as $cell) {
                if (($cell['binding']['fieldCode'] ?? null) === 'photos') {
                    $this->assertSame('row', $cell['binding']['imageConfig']['layout']);
                }
            }
        }

        $this->assertTrue(PrintTemplateBuilder::validate($data, '事故事件报告')->passed());
    }

    public function test_without_a_subform_the_detail_heading_is_dropped_too(): void
    {
        $data = $this->build(false)['data'];

        $this->assertArrayNotHasKey('subformRegions', $data);

        foreach ($data['cells'] as $row) {
            $this->assertNotSame('伤亡人员明细', $row[0]['value'], '没有子表却留了个孤零零的「伤亡人员明细」标题');
        }

        $this->assertTrue(PrintTemplateBuilder::validate($data, '事故事件报告')->passed());
    }

    public function test_system_tokens_survive_text_resolution(): void
    {
        $pattern = ['skeleton' => [
            'colsMm' => [87, 87],
            'blocks' => [['type' => 'grid', 'rows' => [[
                'heightMm' => 8,
                'cells' => [['text' => '第 {{当前页码}} 页 / 共 {{总页数}} 页', 'colspan' => 2]],
            ]]]],
        ]];

        $data = (new PrintTemplateBuilder)->build($pattern, [], $this->fields(), '任意')['data'];

        $this->assertSame('第 {{当前页码}} 页 / 共 {{总页数}} 页', $data['cells'][0][0]['value']);
    }
}

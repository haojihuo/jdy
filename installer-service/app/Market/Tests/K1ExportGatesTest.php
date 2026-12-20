<?php

namespace App\Market\Tests;

use App\Market\Services\ReviewGates;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * K1（线上系统 5「安全隐患随手拍」打包时暴露的两处机审误报）：
 *  ① 单据转换规则带 source/target_definition_id：package_export 没把 definition_id → 栏目的查法交给 Portabilizer，
 *     一律报 UNRESOLVED_DEF_REF / EXTERNAL_REF（G1）和「表单定义 id 夹在字符串里」（G2），构建 BLOCKED；
 *  ② 打印模板子表列宽 210 / 206 与源企业的表单定义 id 撞号，被 G2 当泄漏。
 */
final class K1ExportGatesTest extends MarketTestBase
{
    public function test_docgen_rule_with_definition_ids_exports_clean(): void
    {
        $app = $this->ids['app'];
        $db = $this->tenants->db(self::SRC);
        $def = static fn (int $col): int => (int) $db->first('SELECT MAX(id) AS id FROM form_designer_definitions WHERE column_id = ?', [$col])['id'];
        $hazardDef = $def($this->ids['hazard']);
        $areaDef = $def($this->ids['area']);
        $this->assertGreaterThan(0, $hazardDef);
        $this->assertGreaterThan(0, $areaDef);
        $this->ports->rulesOf(self::SRC)->rules[10] = ['id' => 10, 'name' => '隐患转区域（带定义）', 'status' => 'enabled', 'source_system_id' => $app, 'source_column_id' => $this->ids['hazard'],
            'source_definition_id' => $hazardDef, 'target_system_id' => $app, 'target_column_id' => $this->ids['area'], 'target_definition_id' => $areaDef,
            'config' => ['auto' => ['enabled' => true, 'on' => 'approved'], 'mappings' => [['source_field' => 'title', 'target_field' => 'area_name']]]];

        $t = $this->run_('package_export', self::SRC, ['system_id' => $app, 'kind' => 'system', 'roles' => $this->roles(),
            'package' => ['id' => 'pkg_k1', 'name' => '安全隐患管理', 'version' => '1.0.0', 'publisher' => ['partner_id' => 0, 'name' => '平台']],
            'dept_names' => [41 => ['name' => '安全管理部门', 'hint' => '负责隐患处理的部门']]]);

        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $report = (string) DB::table('pkg_builds')->where('task_id', $t->id)->value('report_json');
        $this->assertSame('OK', $t->result['status'], $report);
        $this->assertStringNotContainsString('UNRESOLVED_DEF_REF', $report);
        $this->assertStringNotContainsString('EXTERNAL_REF', $report);
        $this->assertStringNotContainsString('ext:def#', $report);
    }

    public function test_print_column_widths_are_not_leaks(): void
    {
        $pkg = new PortablePackage(['package' => ['kind' => 'system', 'id' => 'pkg_k1', 'version' => '1.0.0']]);
        $pkg->put('sys', 'system', 'S', null, ['name' => 'S']);
        $pkg->put('col:t', 'column', '台账', 'sys', ['name' => '台账', 'node_type' => 'form']);
        $pkg->put('print:t/a', 'print', '台账打印', 'col:t', ['name' => '台账打印', 'is_default' => true,
            'body' => ['colWidths' => [80, 210], 'rowHeights' => [30, 206], 'subformRegions' => [['colWidths' => [60, 210, 90, 206]]], 'cells' => [[['value' => '']]]]]);
        $needles = ['numbers' => [206 => '表单定义 id', 210 => '表单定义 id']];

        $g2 = (new ReviewGates($this->tenants))->run($pkg, null, null, 0, [], $needles)['gates']['G2'];
        $this->assertSame('pass', $g2['status'], json_encode($g2, JSON_UNESCAPED_UNICODE));

        // 对照：同样的数字出现在不是版面尺寸的位置，照样报泄漏
        $pkg->put('print:t/b', 'print', '台账打印2', 'col:t', ['name' => '台账打印2', 'is_default' => false, 'body' => ['cells' => [[['value' => '', 'sourceId' => 210]]]]]);
        $g2 = (new ReviewGates($this->tenants))->run($pkg, null, null, 0, [], $needles)['gates']['G2'];
        $this->assertSame('fail', $g2['status']);
        $this->assertSame(['$.data.body.cells.0.0.sourceId'], array_column($g2['items'], 'path'));
    }
}

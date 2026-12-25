<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Adapters\Docgen;
use Jdy2\TenantKit\Adapters\Message;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;
use Jdy2\TenantKit\Tests\Market\Support\MemoryDataFactory;
use Jdy2\TenantKit\Tests\Market\Support\MemoryRules;

/**
 * 回环（含适配器对象）：数据源、数据流（含看板绑定数据流输出字段）、消息推送、单据转换。
 * 源企业与目标企业各有一套内存服务；目标企业的数据流字段 id 与源企业不同（按名回查）。
 */
final class AdapterLoopbackTest extends MarketTestCase
{
    private MemoryDataFactory $srcDf;

    private MemoryRules $srcRules;

    protected function setUp(): void
    {
        parent::setUp();
        $app = $this->ids['app'];
        $h = $this->ids['hazard'];
        $this->srcDf = new MemoryDataFactory('src_');
        $this->srcDf->registerDataset($app, $h, '隐患登记', '隐患登记', ['level', 'cost']);
        $this->srcDf->flows[31] = ['id' => 31, 'flow_name' => '隐患汇总', '_sys' => $app, 'schedule' => ['is_enabled' => true, 'preset_key' => 'hourly'],
            'nodes' => [
                ['id' => 1, 'client_id' => 'in1', 'type' => 'input', 'name' => '输入', 'config' => ['dataset_code' => 'cube_'.$app.'_'.$h, 'select_field_codes' => ['level', 'cost']]],
                ['id' => 2, 'client_id' => 'agg', 'type' => 'aggregate', 'name' => '汇总', 'config' => ['group_by' => ['level'], 'metrics' => [['field' => 'cost', 'fn' => 'sum', 'alias' => '费用合计']]]],
                ['id' => 3, 'client_id' => 'out', 'type' => 'output', 'name' => '输出', 'config' => []],
            ],
            'edges' => [['from_node_id' => 1, 'to_node_id' => 2], ['from_node_id' => 2, 'to_node_id' => 3]]];
        $this->srcDf->publishFlow($app, 31);
        // 一个绑定数据流的看板
        $board = $this->srcWriter->createColumn($app, 'dashboard', '费用看板', null, 'seed:b2');
        $def = $this->srcWriter->createPageDefinition($app, $board, 'dashboard', ['pageId' => 'dashboard_'.$board, 'widgets' => [
            ['id' => 'w1', 'type' => 'bar', 'style' => ['w' => 6], 'dataSource' => ['sourceType' => 'dataset', 'sourceId' => 'data_factory:31'], 'dataBinding' => ['x' => ['fieldId' => 'src_31_1', 'fieldName' => '等级'], 'y' => ['fieldId' => 'src_31_2', 'fieldName' => '费用合计']]],
        ]]);
        $this->srcWriter->publishPage($app, $board, $def, null);

        $this->srcRules = new MemoryRules();
        $this->srcRules->messages[5] = ['id' => 5, 'systemid' => $app, 'projectid' => $h, 'title' => '隐患提醒', 'status' => '启用', 'content' => '请及时处理隐患',
            'sendtype' => '安全管理 / 隐患登记::__meta='.rawurlencode((string) json_encode(['systemId' => $app, 'columnId' => $h, 'trigger' => 'submit'], JSON_UNESCAPED_UNICODE)),
            'sendmanids' => 'm:3,f:rectifier'];
        $this->srcRules->rules[9] = ['id' => 9, 'name' => '隐患转区域', 'status' => 'enabled', 'source_system_id' => $app, 'source_column_id' => $h, 'target_system_id' => $app, 'target_column_id' => $this->ids['area'],
            'config' => ['mappings' => [['source_field' => 'title', 'target_field' => 'area_name']], 'conditions' => [['field' => 'level', 'op' => 'eq', 'value' => '重大']]]];
    }

    private function registry(MemoryDataFactory $df, MemoryRules $rules): AdapterRegistry
    {
        return new AdapterRegistry([new DataFactory($df), new Message($rules), new Docgen($rules)]);
    }

    public function test_adapter_objects_round_trip(): void
    {
        $reg = $this->registry($this->srcDf, $this->srcRules);
        ['package' => $pkg1, 'report' => $rep] = $this->exportSource([], $reg->all());
        $this->assertFalse($rep->hasErrors(), json_encode($rep->toArray(), JSON_UNESCAPED_UNICODE));
        foreach (['dataset', 'dataflow', 'message', 'docgen'] as $t) {
            $this->assertNotEmpty($pkg1->ofType($t), '缺 '.$t);
        }
        $page = Canonical::json(array_values(array_filter($pkg1->ofType('page'), static fn ($p) => str_contains(Canonical::json($p['data']), 'data_factory')))[0]['data']);
        $this->assertStringContainsString('"$dffield"', $page);
        $this->assertStringNotContainsString('src_31', $page, '数据流字段 id 不进包');
        $pkgR = Jdpkg::read(Jdpkg::write($pkg1))['package'];

        [$tdb, $tdocs, $tw] = $this->tenant(22);
        $tw->createApp('占位');
        $df = new MemoryDataFactory('tgt_');
        $df->next = 70;
        $rules = new MemoryRules();
        $rules->next = 80;
        $installer = new PackageInstaller($this->registry($df, $rules), new MemoryAssets());
        $res = $installer->install($pkgR, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk4', 'min_schedule_minutes' => 1440]);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $sys = $res['system_id'];

        $flow = array_values($df->flows)[0];
        $this->assertSame('daily_1', $flow['schedule']['preset_key'] ?? null, '定时按套餐收紧');
        $msg = array_values($rules->messages)[0];
        $this->assertSame('m:8,f:rectifier', $msg['sendmanids'], '成员按角色绑定展开，表单字段不动');
        $this->assertStringContainsString(rawurlencode('"systemId":'.$sys), $msg['sendtype']);
        $this->assertSame('启用', $msg['status']);
        $boardCol = (int) substr($res['installed_keys']['col:fei_yong_kan_ban'], 4);
        $pageNow = Canonical::json($this->read($tdb, $tdocs, $sys)->get('page:'.$boardCol)['data']);
        $this->assertStringContainsString('tgt_'.$flow['id'].'_2', $pageNow, '看板绑定到目标企业的数据流字段 id');
        $this->assertStringContainsString('data_factory:'.$flow['id'], $pageNow);

        // 目标企业里也把数据流「发布」了，字段 id 是 tgt_ 前缀；再导出
        $pkg2 = (new Portabilizer(new MemoryAssets()))->export($this->read($tdb, $tdocs, $sys), [
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [7]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [8]]],
            'previous_keys' => $res['installed_keys'],
            'package' => $pkg1->manifest['package'],
        ], $this->registry($df, $rules)->all())['package'];
        // 数据流定时按目标套餐收紧过，属安装侧有意改动：比对时还原
        foreach ($pkg2->ofType('dataflow') as $k => $o) {
            $pkg2->objects[$k]['data']['schedule'] = $pkg1->get($k)['data']['schedule'];
        }
        $diff = [];
        foreach (array_unique(array_merge(array_keys($pkg1->objects), array_keys($pkg2->objects))) as $k) {
            if ($pkg1->hashOf($k) !== $pkg2->hashOf($k)) {
                $diff[$k] = Canonical::json($pkg1->get($k)['data'] ?? null).' <> '.Canonical::json($pkg2->get($k)['data'] ?? null);
            }
        }
        $this->assertSame([], $diff);

        // 回滚：适配器对象一并撤掉
        $rb = $installer->rollback($res['journal'], $tw);
        $this->assertTrue($rb['ok'], json_encode($rb, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $df->flows);
        $this->assertSame([], $df->sources);
        $this->assertSame([], $rules->messages);
        $this->assertSame([], $rules->rules);
    }

    public function test_sql_node_is_rejected_on_export(): void
    {
        $this->srcDf->flows[31]['nodes'][1]['config']['custom_sql'] = 'select 1';
        $rep = $this->exportSource([], $this->registry($this->srcDf, $this->srcRules)->all())['report'];
        $this->assertNotEmpty($rep->ofCode('DATAFLOW_SQL_NODE'));
    }
}

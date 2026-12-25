<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;

/**
 * K1：系统里的自定义页面（custom_page，MZ4 不上架）只有栏目壳，不打进包；只剩自定义页面的分组也不打；
 * 分组里还有别的栏目时分组保留。报告给 warning，不阻断上架。
 */
final class CustomPageSkipTest extends MarketTestCase
{
    public function test_custom_pages_and_emptied_groups_are_not_packaged(): void
    {
        $logical = $this->read($this->src, $this->srcDocs, $this->ids['app']);
        $sys = 'sys:'.$this->ids['app'];
        $logical->put('col:9001', 'column', '数据驾驶舱', $sys, $sys, ['name' => '数据驾驶舱', 'node_type' => 'group']);
        $logical->put('col:9002', 'column', '综合看板', $sys, 'col:9001', ['name' => '综合看板', 'node_type' => 'custom_page']);
        $logical->put('col:9003', 'column', '效能分析', $sys, 'col:9001', ['name' => '效能分析', 'node_type' => 'custom_page']);
        $logical->put('col:9004', 'column', '积分管理', $sys, $sys, ['name' => '积分管理', 'node_type' => 'group']);
        $logical->put('col:9005', 'column', '积分商城', $sys, 'col:9004', ['name' => '积分商城', 'node_type' => 'custom_page']);
        $logical->put('col:9006', 'column', '积分流水', $sys, 'col:9004', ['name' => '积分流水', 'node_type' => 'form']);

        ['package' => $pkg, 'report' => $rep] = (new Portabilizer(new MemoryAssets()))->export($logical, [
            'roles' => $this->roles(),
            'package' => ['id' => 'pkg_safety', 'name' => '安全隐患管理', 'version' => '1.0.0', 'publisher' => ['partner_id' => 0, 'name' => '平台']],
        ]);

        $names = array_map(static fn (array $o): string => (string) $o['name'], $pkg->ofType('column'));
        foreach (['数据驾驶舱', '综合看板', '效能分析', '积分商城'] as $gone) {
            $this->assertNotContains($gone, $names, $gone.' 不该进包');
        }
        $this->assertContains('积分管理', $names, '分组里还有表单，分组保留');
        $this->assertContains('积分流水', $names);
        $skipped = array_filter($rep->toArray(), static fn (array $i): bool => $i['code'] === 'CUSTOM_PAGE_SKIPPED');
        $this->assertCount(3, $skipped);
        $this->assertSame(['warning'], array_values(array_unique(array_column($skipped, 'level'))));
        $this->assertFalse($rep->hasErrors(), json_encode($rep->toArray(), JSON_UNESCAPED_UNICODE));
    }
}

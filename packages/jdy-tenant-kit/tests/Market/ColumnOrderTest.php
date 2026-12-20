<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Archive\Jdpkg;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;

/** 装出来的菜单顺序和源系统一致（以前按业务键的拼音顺序建，「隐患上报」会排到「隐患分派」后面）；顺序不进内容哈希 */
final class ColumnOrderTest extends MarketTestCase
{
    public function test_menu_order_survives_packaging(): void
    {
        $logical = $this->read($this->src, $this->srcDocs, $this->ids['app']);
        $sys = 'sys:'.$this->ids['app'];
        // 名字的拼音顺序和菜单顺序故意不一样
        foreach (['上报', '分派', '复核'] as $i => $n) {
            $logical->put('col:'.(9001 + $i), 'column', $n, $sys, $sys, ['name' => $n, 'node_type' => 'group']);
        }
        $opt = ['roles' => $this->roles(), 'package' => ['id' => 'pkg_order', 'name' => '顺序', 'version' => '1.0.0', 'publisher' => ['partner_id' => 0, 'name' => '平台']]];
        unset($logical->meta['column_sort']);
        $plain = (new Portabilizer(new MemoryAssets()))->export($logical, $opt)['package'];
        $cols = array_keys($logical->ofType('column'));
        foreach ([$cols, array_reverse($cols)] as $round => $order) {
            $logical->meta['column_sort'] = array_flip($order);
            $want = array_values(array_filter(array_map(static fn ($k) => $logical->get($k)['parent'] === $sys ? $logical->get($k)['name'] : null, $order)));
            $this->assertGreaterThan(3, count($want));
            $pkg = (new Portabilizer(new MemoryAssets()))->export($logical, $opt)['package'];
            $this->assertSame($plain->contentHash(), $pkg->contentHash(), '顺序不算内容变化');

            [$tdb, $tdocs, $tw] = $this->tenant(22 + $round);
            $res = (new PackageInstaller(new AdapterRegistry(), new MemoryAssets()))->install(Jdpkg::read(Jdpkg::write($pkg), null)['package'], $tw,
                ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk1']);
            $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
            $t = (new \Jdy2\TenantKit\Store\TableNames())->columns($res['system_id']);
            $got = array_column($tdb->select('SELECT name FROM '.$tdb->q($t).' WHERE system_app_id = ? AND parent_id IS NULL ORDER BY sort_no, id', [$res['system_id']]), 'name');
            $this->assertSame($want, $got, '第 '.($round + 1).' 种顺序');
        }
    }
}

<?php

namespace Tests\Feature;

use App\Rbac\Catalog;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 守护「单一来源」：
 *  1. 发布稿 product/admin-handoff/Y1-权限点.md §2 的每一行（key、名称、级别、菜单）与 App\Rbac\Catalog 逐条一致；
 *  2. 网关 overlay/newcube/backend/config/jdy2_ops_perm.php 里引用的每个点都在字典里，L3 清单与字典一致；
 *  3. 字典已同步入库。
 * 仓库里缺这两个文件（单独部署 ops-service）时跳过对应项。
 */
class CatalogDocTest extends TestCase
{
    private function repo(string $rel): ?string
    {
        foreach ([base_path('../'.$rel), base_path('../../'.$rel)] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }

        return null;
    }

    public function test_doc_table_matches_catalog(): void
    {
        $md = $this->repo('product/admin-handoff/Y1-权限点.md');
        if ($md === null) {
            $this->markTestSkipped('没有 product/admin-handoff/Y1-权限点.md');
        }
        $text = (string) file_get_contents($md);
        preg_match_all('/^\| `(ops:[^`]+)` \| (.+?) \| L(\d) \| (?:`([^`]+)`|—) \|/mu', $text, $m, PREG_SET_ORDER);
        $doc = [];
        foreach ($m as $row) {
            $this->assertArrayNotHasKey($row[1], $doc, '文档里重复：'.$row[1]);
            $doc[$row[1]] = [trim($row[2]), (int) $row[3], ($row[4] ?? '') === '' ? null : $row[4]];
        }
        $cat = [];
        foreach (Catalog::all() as $p) {
            $cat[$p['key']] = [$p['name'], $p['level'], $p['menu']];
        }
        $this->assertSame([], array_values(array_diff(array_keys($cat), array_keys($doc))), '字典有、文档没有（请把行补进 Y1-权限点.md §2）');
        $this->assertSame([], array_values(array_diff(array_keys($doc), array_keys($cat))), '文档有、字典没有');
        foreach ($cat as $k => $v) {
            $this->assertSame($v, $doc[$k], $k.' 的名称 / 级别 / 菜单两边不一致');
        }
        $this->assertMatchesRegularExpression('/## 2\. 权限点全表（'.count($cat).' 个）/u', $text, '标题里的总数要更新');
    }

    public function test_gateway_route_table_only_uses_known_points(): void
    {
        $file = $this->repo('overlay/newcube/backend/config/jdy2_ops_perm.php');
        if ($file === null) {
            $this->markTestSkipped('没有网关 config/jdy2_ops_perm.php');
        }
        $conf = require $file;
        $this->assertIsArray($conf['routes'] ?? null);
        foreach ($conf['routes'] as $i => $r) {
            $this->assertContains($r['m'], ['R', 'W', '*'], "第 $i 行 m");
            $this->assertNotFalse(@preg_match('#^(?:'.$r['p'].')#i', ''), "第 $i 行正则不合法：".$r['p']);
            foreach (explode('|', $r['perm']) as $p) {
                $this->assertTrue($p === '@self' || Catalog::exists($p), "第 $i 行引用了字典里没有的点：$p");
            }
        }
        $l3 = $conf['stepup_perms'] ?? null;
        $this->assertIsArray($l3, '网关表要有 stepup_perms（L3 点清单）');
        $want = Catalog::stepUpKeys();
        sort($want);
        $got = $l3;
        sort($got);
        $this->assertSame($want, $got, '网关 stepup_perms 与字典 L3 点不一致');

        // 守卫规则上的 perm 字段也只能用字典里的点
        $guard = $this->repo('overlay/newcube/backend/app/Http/Middleware/Jdy2PlatformRouteGuard.php');
        if ($guard !== null) {
            preg_match_all("/'(ops:[a-z0-9:|-]+)'/", (string) file_get_contents($guard), $mm);
            $this->assertNotEmpty($mm[1]);
            foreach ($mm[1] as $expr) {
                foreach (explode('|', $expr) as $p) {
                    $this->assertTrue(Catalog::exists($p), '守卫 perm 用了字典里没有的点：'.$p);
                }
            }
        }
    }

    public function test_catalog_synced_to_db(): void
    {
        $this->assertSame(count(Catalog::keys()), DB::table('ops_permissions')->whereNull('deprecated_at')->count());
        $this->assertSame(12, DB::table('ops_roles')->where('builtin', true)->count());
        $this->assertSame(0, DB::table('ops_role_permissions')->where('role_id', $this->roleId('super_admin'))->count(), '超管权限点是动态的，不落表');
        // 再跑一次幂等
        $r = \App\Rbac\PermissionSync::run();
        $this->assertSame(['added' => 0, 'updated' => 0, 'deprecated' => 0, 'roles_created' => 0, 'sod_created' => 0], $r);
        // 字典删掉的点标废弃而不是删除
        DB::table('ops_permissions')->insert(['perm_key' => 'ops:system:gone:view', 'name' => 'x', 'level' => 1, 'group_key' => 'g-system', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, \App\Rbac\PermissionSync::run()['deprecated']);
        $this->assertNotNull(DB::table('ops_permissions')->where('perm_key', 'ops:system:gone:view')->value('deprecated_at'));
    }
}

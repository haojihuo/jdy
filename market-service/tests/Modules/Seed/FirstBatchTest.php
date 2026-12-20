<?php

namespace Tests\Modules\Seed;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Seed\Services\FirstBatch;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\FirstBatchSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * MD · 首批自营商品（契约 MZ16）：种子幂等、只建 DRAFT、经销制字段、组合硬线；命令 dry-run 不写库；--package 走 installer 打包、不上架。
 */
final class FirstBatchTest extends TestCase
{
    private function seedAll(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->seed(FirstBatchSeeder::class);
    }

    public function test_catalog_has_10_to_20_self_operated_products_without_subscription(): void
    {
        $ps = FirstBatch::products();
        $this->assertGreaterThanOrEqual(10, count($ps));
        $this->assertLessThanOrEqual(20, count($ps));
        $this->assertSame(count($ps), count(array_unique(array_column($ps, 'code'))));
        foreach ($ps as $p) {
            $this->assertMatchesRegularExpression('/^com\.platform\.[a-z0-9-]+$/', $p['code']);
            $this->assertContains($p['sku']['pricing_mode'], ['FREE', 'ONE_TIME'], '一期只做免费 / 买断：'.$p['code']);
        }
    }

    public function test_seeder_creates_draft_resale_products_and_is_idempotent(): void
    {
        $this->seedAll();
        $n = count(FirstBatch::products());
        $rows = DB::table('mkt_products')->where('code', 'like', 'com.platform.%')->get();
        $this->assertCount($n, $rows);
        foreach ($rows as $r) {
            $this->assertSame('DRAFT', $r->status, '种子不上架：'.$r->code);
            $this->assertSame(0, (int) $r->owner_partner_id);
            $this->assertSame(1, (int) $r->owner_company_id);
            $this->assertSame(1, (int) $r->seller_partner_id);
            $this->assertSame('RESALE', $r->sale_mode);
            $this->assertSame('platform', $r->source_type);
            $this->assertSame('COPY', $r->install_mode);
            $this->assertNotNull($r->back_category_id);
            $this->assertTrue(DB::table('mkt_product_categories')->where('product_id', $r->id)->exists(), '前台类目：'.$r->code);
            $this->assertNull($r->current_version_id);
        }
        $this->assertSame(0, DB::table('mkt_product_versions')->count(), '种子不建版本');
        $skus = DB::table('mkt_skus')->whereIn('product_id', $rows->pluck('id'))->get();
        $this->assertCount($n, $skus);
        foreach ($skus as $s) {
            $this->assertSame('COPY', $s->install_mode);
            $this->assertContains($s->license_type, ['FREE', 'PERPETUAL']);
            $this->assertSame(1, (int) $s->max_instances);
        }
        $this->assertSame(0, (int) DB::table('mkt_skus')->where('sku_code', 'com.platform.oa-approval.std')->value('list_price_cents'));
        $bundle = DB::table('mkt_products')->where('code', 'com.platform.bundle-jxc-crm')->first();
        $this->assertSame('SAME_OWNER', $bundle->bundle_kind);
        $this->assertSame(2, DB::table('mkt_bundle_items')->where('bundle_product_id', $bundle->id)->count());

        // 平台改过的字段不被覆盖；重跑 inserted=0
        DB::table('mkt_products')->where('code', 'com.platform.jxc')->update(['title' => '平台改过的标题']);
        DB::table('mkt_skus')->where('sku_code', 'com.platform.jxc.std')->update(['list_price_cents' => 188800]);
        $st = app(FirstBatch::class)->seed();
        $this->assertSame(0, $st['products_inserted']);
        $this->assertSame($n, $st['products_kept']);
        $this->assertSame(0, $st['skus_inserted']);
        $this->assertSame(0, $st['links_inserted']);
        $this->assertSame(0, $st['bundle_items_set']);
        $this->assertSame([], $st['warnings']);
        $this->assertSame('平台改过的标题', DB::table('mkt_products')->where('code', 'com.platform.jxc')->value('title'));
        $this->assertSame(188800, (int) DB::table('mkt_skus')->where('sku_code', 'com.platform.jxc.std')->value('list_price_cents'));
        $this->assertCount($n, DB::table('mkt_products')->where('code', 'like', 'com.platform.%')->get());
    }

    public function test_draft_products_are_not_visible_to_buyers(): void
    {
        $this->seedAll();
        $this->getJson('/api/v1/market/products/com.platform.jxc', $this->gw(55))->assertStatus(404);
    }

    public function test_command_dry_run_writes_nothing_and_only_filter(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->artisan('market:seed-first-batch', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('mkt_products')->count());
        $this->artisan('market:seed-first-batch', ['--only' => 'com.platform.nope'])->assertExitCode(2);
        $this->artisan('market:seed-first-batch', ['--only' => 'com.platform.crm,com.platform.visitor'])->assertExitCode(0);
        $this->assertSame(['com.platform.crm', 'com.platform.visitor'], DB::table('mkt_products')->orderBy('code')->pluck('code')->all());
    }

    public function test_package_builds_draft_versions_via_installer_without_listing(): void
    {
        $this->seedAll();
        $tasks = [];
        Http::fake(function (Request $r) use (&$tasks) {
            if (str_contains($r->url(), 'installer.test') && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/tasks')) {
                $tasks[] = $r->data();

                return Http::response(['code' => 'OK', 'data' => ['task_id' => (string) (7000 + count($tasks)), 'status' => 'PENDING']], 201);
            }

            return Http::response(['code' => 'OK', 'data' => []]);
        });
        $map = tempnam(sys_get_temp_dir(), 'fbmap');
        file_put_contents($map, json_encode(['com.platform.jxc' => ['system_id' => 321, 'roles' => [['key' => 'role:warehouse', 'name' => '仓管员', 'members' => [45]]]]]));
        try {
            $this->artisan('market:seed-first-batch', ['--package' => true, '--map' => $map, '--dry-run' => true])->assertExitCode(0);
            $this->assertSame([], $tasks, 'dry-run 不建任务');
            $this->artisan('market:seed-first-batch', ['--package' => true, '--map' => $map])->assertExitCode(0);
            $this->assertCount(1, $tasks, '只有映射了 system_id 的商品打包');
            $t = $tasks[0];
            $this->assertSame('package_export', $t['task_type']);
            $this->assertSame(1, (int) $t['company_id'], '从平台企业导出');
            $this->assertSame(321, (int) $t['payload']['system_id']);
            $this->assertSame('system', $t['payload']['kind']);
            $this->assertSame('com.platform.jxc', $t['payload']['package']['id']);
            $this->assertSame('platform', $t['payload']['source_kind']);
            $pid = (int) DB::table('mkt_products')->where('code', 'com.platform.jxc')->value('id');
            $v = DB::table('mkt_product_versions')->where('product_id', $pid)->first();
            $this->assertSame('1.0.0', $v->version);
            $this->assertSame('PACKAGING', $v->review_status);
            $this->assertSame('DRAFT', DB::table('mkt_products')->where('id', $pid)->value('status'), '打包不改商品状态、不上架');

            // build.done 回来：版本回 DRAFT（等总控提审）
            MarketEvents::emit('installer.build.done', ['task_id' => '7001', 'data' => ['status' => 'OK', 'package_sha256' => str_repeat('b', 64), 'content_hash' => str_repeat('c', 64),
                'inventory' => ['objects' => []], 'manifest' => ['package' => ['id' => 'com.platform.jxc', 'version' => '1.0.0']]]]);
            $v = DB::table('mkt_product_versions')->where('product_id', $pid)->first();
            $this->assertSame('DRAFT', $v->review_status);
            $this->assertSame(str_repeat('b', 64), $v->package_sha256);

            // 重跑：版本已存在 → 跳过，不再建任务
            $this->artisan('market:seed-first-batch', ['--package' => true, '--map' => $map])->assertExitCode(0);
            $this->assertCount(1, $tasks);
        } finally {
            @unlink($map);
        }
    }

    /** 每个系统商品都有源系统蓝图（仓库 server/seed/market/systems；部署目录里没有就跳过） */
    public function test_every_system_product_has_a_blueprint(): void
    {
        $dir = base_path('../server/seed/market');
        if (! is_dir($dir)) {
            $this->markTestSkipped('没有 server/seed/market（部署目录）');
        }
        foreach (FirstBatch::products() as $p) {
            if ($p['product_type'] === 'BUNDLE') {
                continue;
            }
            $f = $dir.'/'.$p['blueprint'];
            $this->assertFileExists($f);
            $bp = json_decode((string) file_get_contents($f), true);
            $this->assertSame($p['source_system'], $bp['system'], $p['code']);
            $roleKeys = array_column($bp['roles'], 'key');
            $colKeys = array_column($bp['columns'], 'key');
            foreach ($bp['columns'] as $c) {
                foreach ($c['approval'] ?? [] as $n) {
                    if (($n['mode'] ?? '') === 'role') {
                        $this->assertContains($n['role'], $roleKeys, $p['code'].' 审批角色');
                    }
                }
                foreach ($c['fields'] ?? [] as $fd) {
                    if (isset($fd['source'])) {
                        $this->assertContains($fd['source'], $colKeys, $p['code'].' 关联数据来源');
                    }
                }
            }
        }
    }
}

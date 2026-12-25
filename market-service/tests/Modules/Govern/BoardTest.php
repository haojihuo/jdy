<?php

namespace Tests\Modules\Govern;

use App\Modules\Catalog\Services\Catalog;
use Illuminate\Support\Facades\DB;

/** 商品管理列表：筛选边界（空值、价格 0、没有规格、特殊字符）、计数、按钮（契约 61 §4.1） */
final class BoardTest extends GovernCase
{
    private function ids(string $qs, int $status = 200): array
    {
        $r = $this->getJson(self::A.'product-board?'.$qs, $this->admin())->assertStatus($status);

        return $status === 200 ? array_column($r->json('data.items'), 'id') : [];
    }

    private function sku(int $pid, array $x): void
    {
        DB::table('mkt_skus')->insert($x + ['product_id' => $pid, 'sku_code' => 'c'.bin2hex(random_bytes(5)), 'name' => 'n', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'install_mode' => 'COPY', 'list_price_cents' => 1, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_price_filters_match_public_prices(): void
    {
        $zero = $this->goods([], ['list_price_cents' => 0]);
        $hundred = $this->goods([], ['list_price_cents' => 10000]);
        $quote = $this->goods([], ['list_price_cents' => 0, 'pricing_mode' => 'QUOTE']);
        $none = $this->goods([], ['list_price_cents' => 0, 'status' => 'DISABLED']);
        $expired = $this->goods([], ['list_price_cents' => 0, 'expires_at' => now()->subMinute()]);
        $private = $this->goods([], ['list_price_cents' => 0, 'private_company_id' => 5]);
        $mixed = $this->goods([], ['list_price_cents' => 5000]);
        $this->sku($mixed, ['list_price_cents' => 0, 'pricing_mode' => 'QUOTE']);
        $this->sku($mixed, ['list_price_cents' => 100, 'private_company_id' => 5]);
        $this->sku($mixed, ['list_price_cents' => 9000]);
        $all = [$zero, $hundred, $quote, $none, $expired, $private, $mixed];

        $prices = Catalog::publicPrices($all);
        foreach ($this->getJson(self::A.'product-board?per_page=100', $this->admin())->json('data.items') as $row) {
            $this->assertSame([$prices[$row['id']]['price_cents'], $prices[$row['id']]['modes']], [$row['price_cents'], $row['pricing_modes']]);
        }
        $want = fn (callable $f) => array_values(array_filter($all, fn ($id) => $f($prices[$id]['price_cents'])));
        $sorted = function (string $qs): array {
            $x = $this->ids($qs);
            sort($x);

            return $x;
        };
        $this->assertSame($want(fn ($c) => $c === 0), $sorted('free=1'));
        $this->assertSame([$zero], $sorted('free=1'));
        $this->assertSame([$hundred, $mixed], $sorted('free=0'));
        $this->assertSame([$zero], $sorted('price_max=0'));
        $this->assertSame([$zero, $hundred, $mixed], $sorted('price_min=0'));
        $this->assertSame([$hundred, $mixed], $sorted('price_min=1'));
        $this->assertSame([$mixed], $sorted('price_min=5000&price_max=9999'));
        $this->assertSame([$quote, $mixed], $sorted('pricing_modes=QUOTE'));
        $this->assertSame($all, $sorted('price_min=&free=&q=&types='));
        // 没有标价的不管升降序都排最后
        $this->assertSame([$zero, $mixed, $hundred], array_slice($this->ids('sort=price:asc'), 0, 3));
        $this->assertSame([$hundred, $mixed, $zero], array_slice($this->ids('sort=price:desc'), 0, 3));
    }

    public function test_unknown_values_are_rejected(): void
    {
        foreach (['types=NOPE', 'statuses=ON_SALE,X', 'owner=me', 'owner_ids=a', 'review=x', 'version=x', 'issues=x', 'free=yes', 'price_min=-1', 'price_max=1.5', 'per_page=101', 'per_page=0', 'page=0', 'sort=id', 'sort=price:up',
            'listed_from=2026-13-01', 'updated_to=x', 'rating_min=6', 'rating_min=a', 'pending=2', 'deleted=2', 'pricing_modes=X', 'types[]=BUNDLE', 'installs_min[]=1'] as $qs) {
            $this->ids($qs, 422);
        }
        $this->getJson(self::A.'product-requests?tab=x', $this->admin())->assertStatus(422);
        $this->getJson(self::A.'product-appeals?status=x', $this->admin())->assertStatus(422);
    }

    public function test_keyword_escapes_wildcards(): void
    {
        $a = $this->goods(['title' => 'MKTMGR-打折50%券']);
        $b = $this->goods(['title' => 'MKTMGR-打折50元券']);
        $c = $this->goods(['title' => 'MKTMGR-a_b!c']);
        $this->goods(['title' => 'MKTMGR-axbxc']);
        $this->assertSame([$a], $this->ids('q='.rawurlencode('50%券')));
        $this->assertSame([$c], $this->ids('q='.rawurlencode('a_b!c')));
        $this->assertContains($b, $this->ids('q='.$b));
        $this->assertCount(4, $this->ids('q=MKTMGR'));
        $this->assertSame([], $this->ids('q='.rawurlencode("' or 1=1 --")));
    }

    public function test_sales_filters_and_sort(): void
    {
        $a = $this->goods();
        $b = $this->goods();
        [$bundle] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'product_type' => 'BUNDLE', 'title' => 'MKTMGR-组'], [], false);
        $order = function (?string $paid, array $lines): void {
            static $n = 0;
            $no = 'O'.(++$n);
            $id = DB::table('mkt_orders')->insertGetId(['order_no' => $no, 'title' => 't', 'company_id' => 5, 'user_id' => 1, 'status' => $paid ? 'COMPLETED' : 'CREATED', 'paid_at' => $paid, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($lines as $i => $l) {
                DB::table('mkt_order_lines')->insert($l + ['order_id' => $id, 'order_no' => $no, 'line_no' => $i + 1, 'company_id' => 5, 'sku_id' => 1, 'product_type' => 'APP_SYSTEM', 'title' => 't', 'fulfill_type' => 'INSTALL', 'status' => 'COMPLETED', 'created_at' => now(), 'updated_at' => now()]);
            }
        };
        $order((string) now(), [['product_id' => $a, 'pay_cents' => 10000, 'refunded_cents' => 4000]]);
        $order((string) now(), [['product_id' => $a, 'bundle_product_id' => $bundle, 'pay_cents' => 3000], ['product_id' => $b, 'bundle_product_id' => $bundle, 'pay_cents' => 2000, 'aftersale_open' => true]]);
        $order(null, [['product_id' => $b, 'pay_cents' => 99999]]);
        $rows = array_column($this->getJson(self::A.'product-board?sort=gmv', $this->admin())->json('data.items'), null, 'id');
        $this->assertSame([[2, 9000], [1, 2000], [1, 5000]], array_map(fn ($i) => [$rows[$i]['orders'], $rows[$i]['gmv_cents']], [$a, $b, $bundle]));
        $this->assertSame([$a, $bundle, $b], $this->ids('sort=gmv'));
        $this->assertSame([$a], $this->ids('orders_min=2'));
        $this->assertCount(2, $this->ids('gmv_min=5000'));
        $as = $this->ids('issues=after_sale');
        sort($as);
        $this->assertSame([$b, $bundle], $as);
        $this->assertSame([], $this->ids('installs_min=1'));
        $this->assertCount(3, $this->ids('installs_min=0'));
    }

    public function test_state_filters_facets_and_deleted(): void
    {
        $on = $this->goods();
        [$own] = $this->makeProduct(['status' => 'DRAFT', 'title' => '自营草稿'], [], false);
        $gone = $this->goods();
        $this->done($gone, 'PRODUCT_FORCE_DELETE', ['urgent' => true, 'reason_code' => 'MALWARE']);
        $this->open($on, 'PRODUCT_PAUSE');
        $f = $this->getJson(self::A.'product-board/facets', $this->admin())->assertOk()->json('data');
        $this->assertSame([2, 1, 1, 1, 1, 0, 1, 2, 0], [$f['all'], $f['on_sale'], $f['draft'], $f['platform'], $f['partner'], $f['reviewing'], $f['pending'], $f['material'], $f['after_sale']]);
        $this->assertSame([$gone], $this->ids('deleted=1'));
        $this->assertNotContains($gone, $this->ids(''));
        $this->assertSame([$on], $this->ids('pending=1'));
        $this->assertSame([$own], $this->ids('owner=platform'));
        $this->assertSame([$on], $this->ids('owner_ids=7'));
        $this->assertSame([$own], $this->ids('version=none'));
        $this->assertSame([$on, $own], array_values(array_unique(array_merge($this->ids('statuses=ON_SALE'), $this->ids('statuses=DRAFT')))));
        DB::table('mkt_product_versions')->where('product_id', $on)->update(['review_status' => 'YANKED']);
        $this->assertSame([$on], $this->ids('version=current_recalled'));
        $this->assertSame([$own], $this->ids('q='.rawurlencode('自营').'&listed_from=&review=none'));
        $this->assertSame([], $this->ids('listed_from='.now()->addDay()->toDateString()));
        $this->assertSame([$on], $this->ids('listed_from='.now()->toDateString().'&listed_to='.now()->toDateString()));
        $o = $this->getJson(self::A.'product-board/owners?q=', $this->admin())->assertOk()->json('data.items');
        $this->assertSame([7, '伙伴7', 1], [$o[0]['id'], $o[0]['name'], $o[0]['products']]);
    }

    public function test_review_filter_uses_latest(): void
    {
        [$a, $b, $c, $d] = [$this->goods(), $this->goods(), $this->goods(), $this->goods()];
        $rv = fn (int $pid, string $st, ?int $open) => DB::table('mkl_reviews')->insert(['review_no' => 'R'.bin2hex(random_bytes(4)), 'product_id' => $pid, 'owner_partner_id' => 7, 'owner_company_id' => 70, 'kind' => 'FIRST', 'stage' => 'x', 'status' => $st, 'open_key' => $open, 'created_at' => now(), 'updated_at' => now()]);
        $rv($a, 'REJECTED', null);
        $rv($b, 'REJECTED', null);
        $rv($b, 'MANUAL', 1);
        $rv($c, 'SIGN_FAILED', 1);
        $this->assertSame([[$a], [$b], [$c], [$d]], [$this->ids('review=rejected'), $this->ids('review=reviewing'), $this->ids('review=release_failed'), $this->ids('review=none')]);
    }

    public function test_material_filter_matches_submit_rules(): void
    {
        $ok = $this->draftProduct(70, 'MKTMGR-资料齐');
        $bad = $this->draftProduct(70, 'MKTMGR-缺截图');
        DB::table('mkt_products')->where('id', $bad)->update(['media' => json_encode(['screenshots' => ['a', 'b']])]);
        $nosku = $this->draftProduct(70, 'MKTMGR-没规格');
        DB::table('mkt_skus')->where('product_id', $nosku)->update(['status' => 'DISABLED']);
        $got = $this->ids('issues=material');
        sort($got);
        $this->assertSame([$bad, $nosku], $got);
        foreach ([$ok, $bad, $nosku] as $id) {
            $p = app(Catalog::class)->product($id);
            $miss = array_filter(app(\App\Modules\Listing\Services\Listings::class)->readiness($p, $this->sellers[70]), fn ($e) => $e['field'] !== 'price');
            $this->assertSame(in_array($id, $got, true), $miss !== []);
        }
    }

    public function test_actions_and_detail(): void
    {
        $pid = $this->goods();
        [$own] = $this->makeProduct();
        $act = fn (int $id) => array_column($this->getJson(self::A."product-board/{$id}", $this->admin())->assertOk()->json('data.row.actions'), null, 'key');
        $x = $act($pid);
        $this->assertSame([false, true, true, true, false], [$x['list']['enabled'], $x['off_shelf']['enabled'], $x['pause']['enabled'], $x['delete']['enabled'], $x['edit']['enabled']]);
        $this->assertSame(['request', 'request', 'direct'], [$x['off_shelf']['mode'], $x['delete']['mode'], $x['emergency_pause']['mode']]);
        $o = $act($own);
        $this->assertSame(['direct', true, false], [$o['delete']['mode'], $o['pause']['enabled'], isset($o['emergency_pause'])]);
        $this->open($pid, 'PRODUCT_PAUSE');
        $this->assertFalse($act($pid)['off_shelf']['enabled']);
        $d = $this->getJson(self::A."product-board/{$pid}", $this->admin())->json('data');
        $this->assertNotEmpty($d['operations']);
        $this->assertCount(1, $d['reviews']);
        $this->assertArrayHasKey('impact', $d);
        $this->getJson(self::A.'product-board/999999', $this->admin())->assertStatus(404);
    }
}

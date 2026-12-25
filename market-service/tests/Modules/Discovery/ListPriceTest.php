<?php

namespace Tests\Modules\Discovery;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductEditor;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Discovery\Services\SearchIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** 市场列表价格：改规格后马上跟着变，口径和详情页、下单一致（12-24 随手拍停用免费规格后首页仍显示「免费」） */
final class ListPriceTest extends TestCase
{
    /** 平台后台存规格（真实接口） @return int sku_id */
    private function sku(int $pid, array $in, ?int $skuId = null): int
    {
        $url = '/api/v1/market/admin/products/'.$pid.'/skus'.($skuId ? '/'.$skuId : '');
        $in += $skuId ? [] : ['name' => '规格', 'pricing_mode' => 'ONE_TIME', 'install_mode' => 'COPY'];

        return (int) ($skuId ? $this->putJson($url, $in, $this->admin()) : $this->postJson($url, $in, $this->admin()))->assertOk()->json('data.id');
    }

    private function product(array $sku = [], array $p = []): array
    {
        [$pid, $sid] = $this->makeProduct($p + ['title' => '测试价格商品', 'first_listed_at' => now()], $sku);
        app(SearchIndex::class)->reindex($pid);

        return [$pid, $sid];
    }

    private function card(int $pid, string $qs = ''): ?array
    {
        foreach ($this->getJson('/api/v1/market/search?size=50'.$qs, $this->gw(5))->assertOk()->json('data.items') as $c) {
            if ($c['product_id'] === $pid) {
                return $c;
            }
        }

        return null;
    }

    private function inHomeFree(int $pid): bool
    {
        return in_array($pid, array_column($this->getJson('/api/v1/market/home', $this->gw(5))->assertOk()->json('data.free'), 'product_id'), true);
    }

    /** 详情页能看到的最低价（没有规格 = null），用来对口径 */
    private function detailMin(int $pid): ?int
    {
        $skus = $this->getJson('/api/v1/market/products/'.DB::table('mkt_products')->where('id', $pid)->value('code'), $this->gw(5))->assertOk()->json('data.skus');

        return $skus === [] ? null : min(array_column($skus, 'list_price_cents'));
    }

    private function assertPrice(?int $cents, int $pid): void
    {
        $c = $this->card($pid);
        $this->assertNotNull($c, '在售商品要留在列表里');
        $this->assertSame($cents, $c['min_price_cents']);
        $this->assertSame($cents === 0, $c['free']);
        $this->assertSame($cents, $this->detailMin($pid), '列表和详情页口径要一致');
        $this->assertSame($cents === 0, $this->inHomeFree($pid));
        $this->assertSame($cents === 0, $this->card($pid, '&free=1') !== null);
    }

    /** 复现用户遇到的：免费 + 1980 + 3980，停用前两个，列表应该是 3980 */
    public function test_disable_restore_reprice_add_and_all_disabled(): void
    {
        [$pid, $free] = $this->product(['list_price_cents' => 0]);
        $this->assertPrice(0, $pid);
        $mid = $this->sku($pid, ['list_price_cents' => 198000]);
        $top = $this->sku($pid, ['list_price_cents' => 498000]);
        $this->assertPrice(0, $pid);

        $this->sku($pid, ['status' => 'DISABLED'], $free);
        $this->assertPrice(198000, $pid);
        $this->sku($pid, ['status' => 'DISABLED'], $mid);
        $this->assertPrice(498000, $pid); // 只剩一个
        $this->sku($pid, ['list_price_cents' => 398000], $top);
        $this->assertPrice(398000, $pid); // 改价
        $this->sku($pid, ['status' => 'ACTIVE'], $mid);
        $this->assertPrice(198000, $pid); // 恢复
        $this->sku($pid, ['list_price_cents' => 50000]);
        $this->assertPrice(50000, $pid); // 新增更便宜的

        foreach (DB::table('mkt_skus')->where('product_id', $pid)->pluck('id') as $id) {
            $this->sku($pid, ['status' => 'DISABLED'], (int) $id);
        }
        $this->assertPrice(null, $pid); // 全停用：留在列表，不标价，不算免费
        $this->sku($pid, ['status' => 'ACTIVE'], $free);
        $this->assertPrice(0, $pid); // 真免费
    }

    public function test_unpriced_stays_out_of_price_filters_and_sorts_last(): void
    {
        [$none, $sid] = $this->product();
        $this->sku($none, ['status' => 'DISABLED'], $sid);
        [$cheap] = $this->product(['list_price_cents' => 100]);
        [$dear] = $this->product(['list_price_cents' => 900]);

        $this->assertNull($this->card($none, '&price_max=100000'));
        $this->assertNull($this->card($none, '&price_min=0'));
        $ids = fn (string $s) => array_column($this->getJson('/api/v1/market/search?sort='.$s, $this->gw(5))->assertOk()->json('data.items'), 'product_id');
        $this->assertSame([$cheap, $dear, $none], $ids('price_asc'));
        $this->assertSame([$dear, $cheap, $none], $ids('price_desc'));
        // 新企业推荐里的「免费」同样不能带上它
        $rec = $this->getJson('/api/v1/market/recommend?scene=new_company', $this->gw(5))->assertOk()->json('data.items.items');
        $this->assertNotContains($none, array_column($rec, 'product_id'));
    }

    public function test_private_expired_and_quote_skus_are_not_public_prices(): void
    {
        [$pid] = $this->product(['list_price_cents' => 100000]);
        $editor = app(ProductEditor::class);
        app(Catalog::class)->createPrivateSku($pid, 77, ['name' => '专属'], 1000, 'quote:T1', now()->addDay()->format('Y-m-d H:i:s'));
        app(SearchIndex::class)->reindex($pid);
        $this->assertPrice(100000, $pid); // 别家的专属报价不外泄

        $old = $editor->saveSku($pid, ['name' => '过期', 'pricing_mode' => 'ONE_TIME', 'install_mode' => 'COPY', 'list_price_cents' => 5]);
        DB::table('mkt_skus')->where('id', $old)->update(['expires_at' => now()->subMinute()]);
        app(SearchIndex::class)->reindex($pid);
        $this->assertPrice(100000, $pid);

        // 询价规格的 0 不是价格；和有价规格并存时仍按有价的显示
        $editor->saveSku($pid, ['name' => '定制', 'pricing_mode' => 'QUOTE', 'install_mode' => 'COPY', 'list_price_cents' => 0]);
        $c = $this->card($pid);
        $this->assertSame(100000, $c['min_price_cents']);
        $this->assertSame(['ONE_TIME', 'QUOTE'], $c['pricing_modes']);

        [$q, $qs] = $this->product(['pricing_mode' => 'QUOTE', 'list_price_cents' => 0]);
        $c = $this->card($q);
        $this->assertNull($c['min_price_cents']);
        $this->assertFalse($c['free']);
        $this->assertSame(['QUOTE'], $c['pricing_modes']);
        $this->assertFalse($this->inHomeFree($q));
        $this->assertNotNull($this->card($q, '&pricing_mode=QUOTE'));
        $this->assertGreaterThan(0, $qs);
    }

    /** 「积分版」只是名字；订阅规格按标价走，单位和「起」由页面按计价方式显示 */
    public function test_subscription_price_and_first_mode_follow_cheapest(): void
    {
        [$pid, $sid] = $this->product(['list_price_cents' => 500000]);
        $this->sku($pid, ['name' => '积分版', 'pricing_mode' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 398000]);
        $c = $this->card($pid);
        $this->assertSame(398000, $c['min_price_cents']);
        $this->assertSame('SUBSCRIPTION', $c['pricing_modes'][0]);
        $this->sku($pid, ['list_price_cents' => 100], $sid);
        $this->assertSame('ONE_TIME', $this->card($pid)['pricing_modes'][0]);
    }

    /** 列表上的价格 = 下单算出来的价格；停用的规格下不了单 */
    public function test_list_price_equals_checkout_price(): void
    {
        [$pid, $free] = $this->product(['list_price_cents' => 0]);
        $paid = $this->sku($pid, ['list_price_cents' => 398000]);
        $this->sku($pid, ['status' => 'DISABLED'], $free);
        $quote = app(\App\Modules\Trade\Services\Checkout::class)->inspect(5, 10, ['sku_id' => $paid]);
        $this->assertTrue($quote['ok']);
        $this->assertSame($this->card($pid)['min_price_cents'], $quote['pay_cents']);
        $this->assertFalse(app(\App\Modules\Trade\Services\Checkout::class)->inspect(5, 10, ['sku_id' => $free])['ok']);
    }

    public function test_product_text_change_and_seller_reprice_refresh_too(): void
    {
        [$pid, $sid] = $this->product();
        $this->putJson('/api/v1/market/admin/products/'.$pid, ['title' => '改过的名字'], $this->admin())->assertOk();
        $this->assertSame('改过的名字', $this->card($pid)['title']);
        // 伙伴端改价走的也是 ProductEditor::saveSku
        app(\App\Modules\Listing\Services\Listings::class)->saveSku($pid, ['list_price_cents' => 12300], ['subject_id' => 0, 'company_id' => 1], 10, $sid);
        $this->assertSame(12300, $this->card($pid)['min_price_cents']);
    }

    public function test_refresh_waits_for_commit_and_is_dropped_on_rollback(): void
    {
        [$pid, $sid] = $this->product();
        $seen = [];
        MarketEvents::on('catalog.product.updated', function (string $t, array $p) use (&$seen) {
            $seen[] = $p['product_id'];
        });
        try {
            DB::transaction(function () use ($pid, $sid, &$seen) {
                app(ProductEditor::class)->saveSku($pid, ['list_price_cents' => 1], $sid);
                $this->assertSame([], $seen);
                throw new RuntimeException('回滚');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([], $seen);
        $this->assertSame(10000, $this->card($pid)['min_price_cents']);
        DB::transaction(fn () => app(ProductEditor::class)->saveSku($pid, ['list_price_cents' => 222], $sid));
        $this->assertSame([$pid], $seen);
        $this->assertSame(222, $this->card($pid)['min_price_cents']);
    }

    public function test_save_succeeds_when_refresh_fails_and_outbox_retries(): void
    {
        [$pid, $sid] = $this->product();
        Schema::rename('mks_search_terms', 'mks_search_terms_x'); // 索引写不进去
        $this->sku($pid, ['list_price_cents' => 777], $sid);
        $this->assertSame(777, (int) DB::table('mkt_skus')->where('id', $sid)->value('list_price_cents'));
        $this->assertSame('FAILED', DB::table('mkt_events')->where('type', 'catalog.product.updated')->orderByDesc('id')->value('status'));
        Schema::rename('mks_search_terms_x', 'mks_search_terms');
        $this->assertSame(10000, $this->card($pid)['min_price_cents']);
        MarketEvents::retryFailed();
        $this->assertSame(777, $this->card($pid)['min_price_cents']);
    }

    public function test_save_succeeds_when_event_table_is_down(): void
    {
        [$pid, $sid] = $this->product();
        Schema::rename('mkt_events', 'mkt_events_x');
        $this->sku($pid, ['list_price_cents' => 888], $sid);
        Schema::rename('mkt_events_x', 'mkt_events');
        $this->assertSame(888, (int) DB::table('mkt_skus')->where('id', $sid)->value('list_price_cents'));
        app(SearchIndex::class)->reindexAll(); // 每晚校对兜底
        $this->assertSame(888, $this->card($pid)['min_price_cents']);
    }

    /** 官网素材市场、分销选品：全停用时不能显示免费 */
    public function test_public_prices_helper_shapes(): void
    {
        Features::reset();
        [$a, $sa] = $this->product(['list_price_cents' => 0]);
        [$b] = $this->product(['list_price_cents' => 900]);
        $this->sku($a, ['status' => 'DISABLED'], $sa);
        $this->assertSame([$a => ['price_cents' => null, 'modes' => []], $b => ['price_cents' => 900, 'modes' => ['ONE_TIME']]], Catalog::publicPrices([$a, $b]));
        $this->assertSame([], Catalog::publicPrices([]));
    }
}

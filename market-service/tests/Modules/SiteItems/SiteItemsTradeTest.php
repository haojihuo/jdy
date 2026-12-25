<?php

namespace Tests\Modules\SiteItems;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/** Q1 · 官网素材买卖：下单 → 付款 → SITE_ITEM 履约只发授权（不建 installer 任务、不进「待安装」）→ site-licenses 可见；跨企业隔离 */
final class SiteItemsTradeTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
    }

    private function siteItem(array $sku): array
    {
        [$pid, $sid, $vid] = $this->makeProduct(['product_type' => 'TEMPLATE', 'template_subtype' => 'site_section', 'title' => '促销横幅'], $sku);
        DB::table('mks_site_packages')->insert(['product_id' => $pid, 'version_id' => $vid, 'owner_partner_id' => 0, 'kind' => 'section', 'item_key' => 'promo', 'site_key' => 'promo',
            'section_type' => 'promo', 'variants' => '[]', 'themes' => '["*"]', 'screenshots' => '[]', 'builtin' => '1', 'check_status' => 'PASSED', 'created_at' => now(), 'updated_at' => now()]);

        return [$pid, $sid, $vid];
    }

    public function test_buy_grants_license_only(): void
    {
        [$pid, $sid] = $this->siteItem(['list_price_cents' => 29900]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->assertSame('SITE_ITEM', DB::table('mkt_order_lines')->where('order_no', $no)->value('fulfill_type'));
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->assertSame('DELIVERED', $line->status);
        $l = DB::table('lic_licenses')->where('id', $line->license_id)->first();
        $this->assertSame(5, (int) $l->company_id);
        $this->assertSame('PERPETUAL', $l->type);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'installer.test') && str_contains($r->url(), '/tasks'));
        $this->assertSame(0, DB::table('lic_installations')->where('license_id', $l->id)->count());
        // 回调重放不重复发授权
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $pid)->count());
        $d = $this->getJson('/api/v1/internal/market/site-licenses?company_id=5', $this->internal('site-service'))->assertOk();
        $this->assertTrue($d->json('data.items.0.valid'));
        $this->assertSame('promo', $d->json('data.items.0.site_key'));
        $this->assertSame([], $this->getJson('/api/v1/internal/market/site-licenses?company_id=6', $this->internal('site-service'))->json('data.items'));
    }

    public function test_subscription_site_item_expires(): void
    {
        \App\Modules\Core\Services\Features::override(['subscription' => true]);
        [$pid, $sid] = $this->siteItem(['pricing_mode' => 'SUBSCRIPTION', 'license_type' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 12000]);
        $no = $this->buy(7, [['sku_id' => $sid]]);
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
        $l = DB::table('lic_licenses')->where('company_id', 7)->where('product_id', $pid)->first();
        $this->assertSame('SUBSCRIPTION', $l->type);
        $this->assertNotNull($l->expires_at);
        DB::table('lic_licenses')->where('id', $l->id)->update(['state' => 'EXPIRED']);
        $this->assertFalse($this->getJson('/api/v1/internal/market/site-licenses?company_id=7', $this->internal('site-service'))->json('data.items.0.valid'));
        $this->assertNotNull(Clock::parse((string) $l->expires_at));
    }
}

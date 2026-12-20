<?php

namespace Tests\Modules\Service;

use App\Modules\Core\Services\Features;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Trade\BillingFake;

/**
 * MS2 测试公共件：在 MA 的 BillingFake 之前挂一层 partner MarketFulfil 假服务（P8 / P9 / 试装沙箱），其他请求交给 BillingFake。
 *   $this->fulfil['delegation-drafts'] = fn (array $body) => Http::response(...)   // 改某个口的应答
 *   $this->fulfilCalls                                                            // 记下所有 fulfil 请求 [path, method, body]
 */
trait Ms2Fakes
{
    use BillingFake;

    /** @var array<string, callable> */
    protected array $fulfil = [];

    /** @var list<array{0: string, 1: string, 2: array}> */
    protected array $fulfilCalls = [];

    protected function fakeMs2(): void
    {
        Http::fake(function (Request $r) {
            if (! preg_match('#partner\.test/api/v1/internal/partner/market/fulfil/([\w\-]+)#', $r->url(), $m)) {
                return null;
            }
            $this->fulfilCalls[] = [$m[1], $r->method(), $r->data()];
            if (isset($this->fulfil[$m[1]])) {
                return ($this->fulfil[$m[1]])($r->data(), $r);
            }

            return match ($m[1]) {
                'cooperations' => Http::response(['code' => 'OK', 'data' => ['cooperation_id' => 501, 'created' => true]]),
                'delegation-drafts' => Http::response(['code' => 'OK', 'data' => ['state' => 'DRAFT', 'delegation_id' => 601, 'delegation_no' => 'DL261210000601']]),
                'trial-sandboxes' => Http::response(['code' => 'OK', 'data' => $r->method() === 'DELETE' ? ['state' => 'DESTROYED'] : ['sandbox_company_id' => 9001]]),
                default => Http::response(['code' => 'OK', 'data' => []]),
            };
        });
        $this->fakeServices();
    }

    protected function pay(string $no): void
    {
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
    }

    /** 伙伴 7（企业 70）的服务商品：两个里程碑 40% / 60%，标价 1000 元 */
    protected function serviceProduct(array $spec = [], array $sku = [], int $partner = 7, int $company = 70): array
    {
        Features::override(['service_products' => true, 'service_standalone' => true]);

        return $this->makeProduct(['product_type' => 'SERVICE', 'owner_partner_id' => $partner, 'owner_company_id' => $company, 'listing_role_id' => 33, 'title' => '实施服务'],
            $sku + ['pricing_mode' => 'ONE_TIME', 'list_price_cents' => 100000, 'spec' => json_encode($spec, JSON_UNESCAPED_UNICODE),
                'milestones' => json_encode([['name' => '需求确认', 'pct' => 40], ['name' => '上线交付', 'pct' => 60]], JSON_UNESCAPED_UNICODE)], false);
    }

    protected function seller(int $subject = 7): void
    {
        $this->sellerCtx = ['subject_id' => $subject, 'team_roles' => ['owner']];
    }

    protected function outbox(): void
    {
        $this->artisan('market:outbox')->assertExitCode(0);
    }

    protected function wo(string $orderNo): object
    {
        return DB::table('mkv_work_orders')->where('order_no', $orderNo)->first();
    }
}

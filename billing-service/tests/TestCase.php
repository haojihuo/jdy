<?php

namespace Tests;

use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** 订单 / 分润 / 退款这些算法用例用固定的一套价格和额度算账，不跟着线上调价变；要测线上现价的用例把它设成 false */
    protected bool $fixedCatalog = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogSeeder::class);
        if ($this->fixedCatalog) {
            $this->useFixedCatalog();
        }
    }

    private function useFixedCatalog(): void
    {
        // 假的对公账户，只为走通转账流程
        config(['billing.channels.BANK_TRANSFER.payee_name' => '测试收款户', 'billing.channels.BANK_TRANSFER.payee_account' => '000111']);
        foreach (['BASIC_MONTH' => 39900, 'BASIC_YEAR' => 399000, 'PRO_MONTH' => 99900, 'PRO_YEAR' => 999000, 'FLAGSHIP_YEAR' => 2999000] as $code => $price) {
            DB::table('skus')->where('code', $code)->update(['price_cents' => $price, 'status' => 1]);
        }
        foreach (['FREE' => 100, 'BASIC' => 1000, 'PRO' => 3000, 'FLAGSHIP' => 10000] as $code => $points) {
            DB::table('point_monthly')->where('edition_code', $code)->update(['points' => $points]);
        }
        foreach (['FREE' => '免费版', 'BASIC' => '基础版', 'PRO' => '专业版', 'FLAGSHIP' => '旗舰版'] as $code => $name) {
            DB::table('editions')->where('code', $code)->update(['name' => $name]);
        }
        $limits = [
            'max_employees' => [10, 30, 100, 500], 'max_cube_systems' => [1, 3, 10, 50],
            'max_records' => [5000, 100000, 1000000, 10000000], 'storage_mb' => [1024, 20480, 102400, 1048576],
        ];
        foreach ($limits as $meter => $values) {
            foreach (['FREE', 'BASIC', 'PRO', 'FLAGSHIP'] as $i => $code) {
                DB::table('edition_quotas')->where('edition_code', $code)->where('meter_key', $meter)->update(['limit_value' => $values[$i]]);
            }
        }
    }

    /** 内部接口请求头 */
    protected function internal(int $companyId, string $service = 'ai-service'): array
    {
        return [
            // X1：partner-service 用自己的专用口令（伙伴资金 / 权益路由只认它）；其他服务用公共口令
            'X-Billing-Internal-Token' => match ($service) {
                'partner-service' => 'test-partner-token',
                'market-service' => 'test-market-token',
                default => 'test-internal-token',
            },
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => '0',
            'X-Service-Name' => $service,
        ];
    }

    /** 网关转发的企业端 / 平台端请求头 */
    protected function gw(int $companyId, int $userId = 10, string $role = 'super_admin', bool $platformAdmin = false): array
    {
        return [
            'X-Billing-Gateway-Token' => 'test-gateway-token',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role,
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
        ];
    }

    protected function admin(int $userId = 900): array
    {
        return $this->gw(1, $userId, 'super_admin', true);
    }

    protected function commit(int $cid, string $meter, int $qty, string $key, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/internal/billing/commit', ['meter' => $meter, 'qty' => $qty, 'idempotency_key' => $key] + $extra, $this->internal($cid));
    }

    /** 给企业指派版本（直接走服务，不经接口） */
    protected function putOn(int $cid, string $edition, ?string $expires = '+30 days', string $cycle = 'MONTH'): void
    {
        app(\App\Billing\SubscriptionService::class)->assign($cid, $edition, $expires ? now()->modify($expires) : null, $cycle, 0, 'test');
    }

    /** 直接记一笔充值入账（借在途 贷现金），模拟转账审核通过 */
    protected function fund(int $cid, int $cash, int $gift = 0): void
    {
        DB::transaction(function () use ($cid, $cash, $gift): void {
            $w = app(\App\Billing\WalletService::class);
            if ($cash > 0) {
                $w->post($cid, 'RECHARGE', 'T', 'test-fund-cash-'.$cid.'-'.uniqid(), [['CHANNEL_IN_TRANSIT', 'D', $cash], ['COMPANY_CASH', 'C', $cash]]);
            }
            if ($gift > 0) {
                $w->post($cid, 'ADJUST', 'T', 'test-fund-gift-'.$cid.'-'.uniqid(), [['ADJUSTMENT', 'D', $gift], ['COMPANY_GIFT', 'C', $gift]]);
            }
        });
    }
}

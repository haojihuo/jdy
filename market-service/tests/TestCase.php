<?php

namespace Tests;

use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\MarketEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

/**
 * 公共测试基类（各包共用）：内存 sqlite + RefreshDatabase。头部口令都是 phpunit.xml 里的测试假值。
 * 进程内事件监听器是静态注册表：每个用例建应用前清空，避免重复注册。
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        MarketEvents::forget();
        Features::reset();
        parent::setUp();
        // 商品处理单批准前会问网关「这个人还在不在职」；测试里缺省都在职
        $this->app->instance(\App\Modules\Core\Services\PlatformStaff::class, new \Tests\Modules\Govern\FakeStaff);
    }

    /** 网关转发的企业端 / 伙伴端 / 平台端请求头（契约 §2） */
    protected function gw(int $companyId, int $userId = 10, string $role = 'super_admin', bool $platformAdmin = false, ?int $delegateId = null): array
    {
        return array_filter([
            'X-Market-Gateway-Token' => 'test-gateway-token',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role,
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
            'X-Delegate-Id' => $delegateId !== null ? (string) $delegateId : null,
        ], fn ($v) => $v !== null);
    }

    /** 平台管理员（平台企业 1 的超管） */
    protected function admin(int $userId = 900): array
    {
        return $this->gw(1, $userId, 'super_admin', true);
    }

    protected function internal(string $service = 'test'): array
    {
        // installer-events、install-token/verify 只认 installer 专用口令（S4）
        return ['X-Market-Internal-Token' => $service === 'installer' ? 'test-installer-token' : 'test-internal-token', 'X-Service-Name' => $service];
    }

    /** 造一个在售商品 + SKU（+ 已发布版本），返回 [product_id, sku_id, version_id] */
    protected function makeProduct(array $p = [], array $sku = [], bool $withVersion = true): array
    {
        $code = $p['code'] ?? 'com.platform.t'.bin2hex(random_bytes(3));
        $pid = (int) DB::table('mkt_products')->insertGetId($p + ['code' => $code, 'product_type' => 'APP_SYSTEM', 'title' => '测试应用', 'owner_partner_id' => 0, 'owner_company_id' => 1,
            'status' => 'ON_SALE', 'install_mode' => 'COPY', 'created_at' => now(), 'updated_at' => now()]);
        $vid = null;
        if ($withVersion) {
            $vid = (int) DB::table('mkt_product_versions')->insertGetId(['product_id' => $pid, 'version' => '1.0.0', 'package_sha256' => str_repeat('a', 64), 'review_status' => 'RELEASED',
                'released_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('mkt_products')->where('id', $pid)->update(['current_version_id' => $vid]);
        }
        $sid = (int) DB::table('mkt_skus')->insertGetId($sku + ['product_id' => $pid, 'sku_code' => $code.'.s'.bin2hex(random_bytes(2)), 'name' => '标准版', 'pricing_mode' => 'ONE_TIME',
            'license_type' => 'PERPETUAL', 'install_mode' => 'COPY', 'list_price_cents' => 10000, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);

        return [$pid, $sid, $vid];
    }
}

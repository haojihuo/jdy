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
        \Jdy2\OpsClient\SameStaff::useMap(array_combine(range(1, 9999), range(1, 9999))); // 默认每个账号都登记为一位员工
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

    /** 双审认人被拒时可能的错误码 */
    protected const STAFF_REFUSED = ['STAFF_NOT_REGISTERED', 'REQUESTER_NOT_REGISTERED', 'STAFF_MAP_UNAVAILABLE', 'STAFF_IDENTITY_MISSING', 'REQUESTER_IDENTITY_MISSING',
        'TWO_PERSON_REQUIRED', 'DUAL_REVIEW_REQUIRED', 'SAME_PERSON'];

    /**
     * RT1：认不出人的每一种情况都跑一遍 $refused（应当被拒绝且什么都不改）：审核人没登记、发起人没登记、两个都没登记、对照表没有、坏了、过期。
     * $requester = 0：只查一个人的入口（发起，或发起人本来就不是员工）。跑完恢复成默认对照表。
     */
    protected function eachBadStaffMap(int $requester, int $reviewer, callable $refused): void
    {
        $all = array_combine(range(1, 9999), range(1, 9999));
        $people = array_map(static fn (int $s): string => 'staff-'.$s, $all);
        $f = tempnam(sys_get_temp_dir(), 'rt1map');
        $file = static function (string $body) use ($f): void {
            \Jdy2\OpsClient\SameStaff::useMap(null);
            file_put_contents($f, $body);
            \Jdy2\OpsClient\SameStaff::useMapFile($f);
        };
        $bad = ['审核人没登记' => static fn () => \Jdy2\OpsClient\SameStaff::useMap(array_diff_key($all, [$reviewer => 1]))]
            + ($requester > 0 ? ['发起人没登记' => static fn () => \Jdy2\OpsClient\SameStaff::useMap(array_diff_key($all, [$requester => 1])),
                '两个都没登记' => static fn () => \Jdy2\OpsClient\SameStaff::useMap(array_diff_key($all, [$requester => 1, $reviewer => 1]))] : [])
            + ['审核人没登记证件' => static fn () => \Jdy2\OpsClient\SameStaff::useMap($all, [], array_diff_key($people, [$reviewer => 1]))]
            + ($requester > 0 ? ['发起人没登记证件' => static fn () => \Jdy2\OpsClient\SameStaff::useMap($all, [], array_diff_key($people, [$requester => 1])),
                '同一个人登记成两位员工' => static fn () => \Jdy2\OpsClient\SameStaff::useMap($all, [], [$requester => 'same-person-zz', $reviewer => 'same-person-zz'] + $people)] : [])
            + ['对照表坏了' => static fn () => $file('{bad'), '对照表过期' => static fn () => $file((string) json_encode(['v' => 1, 'at' => date(DATE_ATOM, time() - 7200), 'users' => $all])),
                '对照表没有' => static function () use ($f): void {
                    \Jdy2\OpsClient\SameStaff::useMap(null);
                    \Jdy2\OpsClient\SameStaff::useMapFile($f.'-none');
                }];
        try {
            foreach ($bad as $name => $set) {
                $set();
                $refused($name);
            }
        } finally {
            @unlink($f);
            \Jdy2\OpsClient\SameStaff::useMapFile(null);
            \Jdy2\OpsClient\SameStaff::useMap($all);
        }
    }

    /** 被拒绝的应答：409 + 双审认人的错误码；认出是同一个人时是各处原来的「不能自己审」码 */
    protected function assertStaffRefused(\Illuminate\Testing\TestResponse $r, string $name): void
    {
        $this->assertContains($r->status(), [403, 409], $name.' '.$r->getContent());
        $this->assertContains($r->json('code'), self::STAFF_REFUSED, $name.' '.$r->getContent());
    }
}

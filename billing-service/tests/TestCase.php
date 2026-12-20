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

    protected function setUp(): void
    {
        parent::setUp();
        \Jdy2\OpsClient\SameStaff::useMap(array_combine(range(1, 9999), range(1, 9999))); // 默认每个账号都登记为一位员工
        $this->seed(CatalogSeeder::class);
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

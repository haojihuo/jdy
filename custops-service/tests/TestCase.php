<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/** 内存 sqlite + RefreshDatabase；口令都是 phpunit.xml 里的测试假值 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Jdy2\OpsClient\SameStaff::useMap(array_combine(range(1, 9999), range(1, 9999))); // 默认每个账号都登记为一位员工
    }

    /** 网关转发的平台管理员请求头（C0 §4.1） */
    protected function gw(int $userId = 900, bool $platformAdmin = true, string $token = 'test-gateway-token'): array
    {
        return [
            'X-Custops-Gateway-Token' => $token,
            'X-Company-Id' => '1',
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => 'super_admin',
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
            'X-Request-Id' => 'req-test-0001',
            'Accept' => 'application/json',
        ];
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

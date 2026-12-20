<?php

namespace Tests;

use App\Rbac\PermissionSync;
use App\TwoFactor\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** 内存 sqlite + RefreshDatabase；口令都是 phpunit.xml 里的测试假值 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionSync::run();
    }

    /** 网关转发来的请求头 */
    protected function gw(int $userId, string $role = 'admin', array $extra = [], int $companyId = 1, string $token = 'test-ops-gateway'): array
    {
        return array_merge([
            'X-Ops-Gateway-Token' => $token,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role,
            'X-User-Name' => 'u'.$userId,
            'Accept' => 'application/json',
        ], $extra);
    }

    protected function roleId(string $code): int
    {
        return (int) DB::table('ops_roles')->where('code', $code)->value('id');
    }

    /** 直接建员工（测试夹具；生产里授角色走双审）。$identity：缺省每个账号各是一个登记过证件的人；false = 没登记；字符串 = 给定摘要 */
    protected function makeStaff(int $userId, array $roleCodes = [], string $status = 'active', bool $totp = false, bool|string $identity = true): int
    {
        $sid = (int) DB::table('ops_staff')->insertGetId([
            'identity_digest' => $identity === true ? hash('sha256', 'test-person-'.$userId) : ($identity === false ? null : $identity),
            'linked_user_id' => $userId, 'name' => '员工'.$userId, 'status' => $status, 'roles_version' => 1, 'enrolled_via' => 'manual',
            'totp_secret' => $totp ? Crypt::encryptString($this->secret($userId)) : null, 'totp_enabled_at' => $totp ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($roleCodes as $c) {
            DB::table('ops_staff_roles')->insert(['staff_id' => $sid, 'role_id' => $this->roleId($c), 'created_at' => now()]);
        }

        return $sid;
    }

    /** 测试用确定性 TOTP 密钥（base32） */
    protected function secret(int $userId): string
    {
        return Totp::base32Encode(str_pad('ops-test-secret-'.$userId, 20, 'x'));
    }

    protected function totpNow(int $userId, int $offsetSteps = 0): string
    {
        return Totp::code($this->secret($userId), Totp::step() + $offsetSteps);
    }

    /** 走真接口换一张 2FA 凭证，返回头 */
    protected function stepUp(int $userId, string $role = 'admin', int $offset = 0): array
    {
        $r = $this->postJson('/api/v1/ops/2fa/verify', ['code' => $this->totpNow($userId, $offset)], $this->gw($userId, $role));
        $r->assertOk();

        return ['X-Ops-Verify-Token' => $r->json('data.verify_token')];
    }
}

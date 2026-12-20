<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** jdy2 overlay（XC 管理员权限）：普通员工只看得到能进入的系统；成员旧授权收回记操作日志 */
class Jdy2AdminRightsGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|admin-rights', 'Accept' => 'application/json'];

    private string $identity = '员工';

    private int $listStatus = 200;

    private string $spool = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->spool = sys_get_temp_dir().'/xc-spool-'.bin2hex(random_bytes(6));
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_log.enabled' => true, 'jdy2_log.spool_dir' => $this->spool, 'jdy2_log.spool_min_free_mb' => 0,
        ]);
        GatewayIdentity::flushMemo();
        Cache::flush();
        // 测试里 HTTP Kernel 比 Provider 晚建，会把鉴权别名冲回上游的类；这里按真实顺序补挂
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        (new \App\Providers\Jdy2GatewayGuardServiceProvider($this->app))->boot();
        Http::fake(function (ClientRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                str_contains($path, '/auth/me') => Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => $this->identity, 'company_status' => 'active']),
                str_contains($path, '/companies/me/subscription') => Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true]),
                str_ends_with($path, '/system-apps/accessible') => Http::response([['id' => 1]], $this->listStatus),
                str_ends_with($path, '/system-apps/designable') => Http::response([['id' => 3]]),
                str_ends_with($path, '/system-apps') => Http::response([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'secret'], ['id' => 3, 'name' => 'c']]),
                preg_match('#/system-apps/\d+$#', $path) === 1 => Http::response(['id' => 2, 'name' => 'secret']),
                str_contains($path, '/org/members/') => Http::response(['message' => 'ok', 'revoked_grants' => [
                    ['iam_user_id' => 50, 'user_id' => 9, 'display_name' => '张三', 'reason' => 'removed', 'perm_groups' => ['组甲'], 'systems' => ['系统甲'], 'publish_scopes' => 1, 'menus' => 0],
                ]]),
                default => Http::response([]),
            };
        });
    }

    protected function tearDown(): void
    {
        if ($this->spool !== '' && is_dir($this->spool)) {
            array_map('unlink', glob($this->spool.'/*') ?: []);
            @rmdir($this->spool);
        }
        parent::tearDown();
    }

    public function test_employee_sees_only_systems_he_can_enter(): void
    {
        $r = $this->getJson('/api/v1/system-apps', self::AUTH)->assertOk();
        $this->assertSame([1, 3], array_column($r->json(), 'id'));
        $this->assertStringNotContainsString('secret', (string) $r->getContent());
        $this->getJson('/api/v1/system-apps/2', self::AUTH)->assertStatus(404);
        $this->getJson('/api/v1/system-apps/1', self::AUTH)->assertOk();
    }

    public function test_admins_still_see_everything(): void
    {
        foreach (['管理员', '企业超级管理员'] as $identity) {
            $this->identity = $identity;
            $this->assertCount(3, $this->getJson('/api/v1/system-apps', self::AUTH)->assertOk()->json());
            $this->getJson('/api/v1/system-apps/2', self::AUTH)->assertOk();
        }
    }

    public function test_lookup_failure_does_not_leak_the_list(): void
    {
        $this->listStatus = 500;
        $this->getJson('/api/v1/system-apps', self::AUTH)->assertStatus(502);
        $this->getJson('/api/v1/system-apps/2', self::AUTH)->assertStatus(502);
    }

    public function test_revoked_grants_are_written_to_the_operation_log(): void
    {
        $this->identity = '企业超级管理员';
        $this->deleteJson('/api/v1/org/members/50', [], self::AUTH)->assertOk();
        $lines = implode('', array_map('file_get_contents', glob($this->spool.'/*') ?: []));
        $this->assertStringContainsString('member.grants_revoked', $lines);
        $this->assertStringContainsString('组甲', $lines);
    }
}

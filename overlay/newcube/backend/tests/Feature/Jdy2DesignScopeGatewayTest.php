<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * jdy2 overlay（P4 系统搭建权限）：有设计器维护权限、只许搭系统 1 的管理员，不能改本企业的系统 2。
 * 在没修之前的代码上跑，outside 这一组会失败，即越权的证据。
 */
class Jdy2DesignScopeGatewayTest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 1|design-scope', 'Accept' => 'application/json'];

    /** @var list<int> */
    private array $designable = [1];

    private int $designableStatus = 200;

    private string $level = 'admin';

    private int $creator = 99;

    private string $maintain = 'edit';

    private int $maintainStatus = 200;

    /** @var list<string> 真正写到下游的请求 */
    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub', 'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.print_url' => 'http://print.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_delegation.design_lock' => false,
        ]);
        GatewayIdentity::flushMemo();
        Cache::flush();
        // 测试里 HTTP Kernel 比 Provider 晚建，会把 Provider 加进 api 组的守卫（打印）冲掉；真实请求是先建 Kernel。这里按真实顺序补挂
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        (new \App\Providers\Jdy2DataPlaneGuardServiceProvider($this->app))->boot();
        Http::fake(function (ClientRequest $r) {
            $url = $r->url();
            if (str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'company_status' => 'active']);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active', 'exempt' => true]);
            }
            if (str_contains($url, '/admin-perm/effective')) {
                return Http::response(['permission_level' => $this->level, 'perm_keys' => []]);
            }
            if (str_contains($url, '/form-designer/maintain-access')) {
                return Http::response(['access' => $this->maintain], $this->maintainStatus);
            }
            if (str_contains($url, '/system-apps/designable')) {
                return Http::response(array_map(static fn (int $id): array => ['id' => $id], $this->designable), $this->designableStatus);
            }
            if ($r->method() === 'GET' && preg_match('#/api/v1/system-apps/(\d+)$#', $url, $m) === 1) {
                return Http::response(['id' => (int) $m[1], 'created_by_user_id' => $this->creator]);
            }
            if ($r->method() !== 'GET') {
                $this->writes[] = $r->method().' '.$url;
            }

            return Http::response(['id' => 1, 'ok' => true]);
        });
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function writes(): array
    {
        $schema = ['formSchema' => ['title' => 't'], 'fieldSchema' => []];

        return [
            '保存表单' => ['POST', 'forms/designer/definitions', ['system_id' => '{S}', 'column_id' => 7, 'schema' => $schema]],
            '新建栏目' => ['POST', 'system-apps/{S}/columns', ['node_type' => 'form', 'name' => 'x']],
            '栏目改名' => ['PUT', 'system-apps/{S}/columns/7/name', ['name' => 'x']],
            '栏目移动' => ['PUT', 'system-apps/{S}/columns/7/move', ['prev_id' => 3]],
            '栏目删除' => ['DELETE', 'system-apps/{S}/columns/7', []],
            '栏目恢复' => ['POST', 'system-apps/{S}/columns/7/restore', []],
            '系统改名' => ['PUT', 'system-apps/{S}', ['name' => 'x']],
            '系统删除' => ['DELETE', 'system-apps/{S}', []],
            '保存审批流' => ['POST', 'approval-flows', ['system_id' => '{S}', 'column_id' => 7, 'flow' => ['nodes' => [['id' => 'a']]]]],
            '启用审批流' => ['POST', 'approval-flows/3/enable', ['system_id' => '{S}']],
            '删除审批流' => ['DELETE', 'approval-flows/3?system_id={S}', []],
            '新建打印模板' => ['POST', 'print-templates', ['system_id' => '{S}', 'column_id' => 7, 'name' => 'x', 'data' => ['a' => 1]]],
            '删除打印模板' => ['DELETE', 'print-templates/3', []],
        ];
    }

    private function send(array $case, int $system): int
    {
        [$method, $path, $body] = $case;
        $body = array_map(static fn ($v) => $v === '{S}' ? $system : $v, $body);

        return $this->json($method, '/api/v1/'.str_replace('{S}', (string) $system, $path), $body, self::AUTH + ['X-System-Id' => (string) $system])->getStatusCode();
    }

    #[DataProvider('writes')]
    public function test_outside_scope_is_denied(string $method, string $path, array $body): void
    {
        $this->assertSame(403, $this->send([$method, $path, $body], 2));
        $this->assertSame([], $this->writes, '被拒的请求不应写到下游');
    }

    #[DataProvider('writes')]
    public function test_inside_scope_still_works(string $method, string $path, array $body): void
    {
        $this->assertLessThan(300, $this->send([$method, $path, $body], 1));
        $this->assertNotSame([], $this->writes);
    }

    #[DataProvider('writes')]
    public function test_super_admin_still_works(string $method, string $path, array $body): void
    {
        $this->level = 'super_admin';
        $this->designable = [1, 2];
        $this->assertLessThan(300, $this->send([$method, $path, $body], 2));
    }

    public function test_creator_keeps_access_to_own_system(): void
    {
        $this->creator = 5;
        $this->assertLessThan(300, $this->send(self::writes()['保存表单'], 2));
        $this->assertLessThan(300, $this->send(self::writes()['新建栏目'], 2));
        $this->assertLessThan(300, $this->send(self::writes()['系统改名'], 2));
    }

    public function test_legacy_column_route_is_super_admin_only(): void
    {
        $this->putJson('/api/v1/columns/7/name', ['name' => 'x'], self::AUTH)->assertStatus(403);
        $this->assertSame([], $this->writes);
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->level = 'super_admin';
        $this->putJson('/api/v1/columns/7/name', ['name' => 'x'], self::AUTH)->assertOk();
    }

    public function test_scope_lookup_failure_does_not_write(): void
    {
        $this->designableStatus = 500;
        $this->assertSame(502, $this->send(self::writes()['保存表单'], 1));
        $this->assertSame([], $this->writes);
    }

    public function test_create_system_needs_maintain_permission(): void
    {
        $send = fn (): \Illuminate\Testing\TestResponse => $this->postJson('/api/v1/system-apps', ['name' => '新系统'], self::AUTH);

        $this->maintain = 'none';
        $this->level = 'employee';
        $r = $send()->assertStatus(403);
        $this->assertStringContainsString('没有新建系统的权限', (string) $r->json('message'));
        $this->assertSame([], $this->writes);

        $this->maintainStatus = 500;
        $send()->assertStatus(502);
        $this->assertSame([], $this->writes);

        $this->maintain = 'edit';
        $this->maintainStatus = 200;
        $this->assertLessThan(300, $send()->getStatusCode());
        $this->assertCount(1, $this->writes);
    }

    public function test_rename_and_delete_system_need_maintain_permission(): void
    {
        $this->maintain = 'none';
        $this->assertSame(403, $this->send(self::writes()['系统改名'], 1));
        $this->assertSame(403, $this->send(self::writes()['系统删除'], 1));
        $this->assertSame([], $this->writes);

        // XC：自己建的系统也要现在还有维护权限，降为员工的原创建者不行
        $this->creator = 5;
        foreach ([1, 2] as $system) {
            $this->assertSame(403, $this->send(self::writes()['系统改名'], $system));
            $this->assertSame(403, $this->send(self::writes()['系统删除'], $system));
        }
        $this->assertSame([], $this->writes);
    }
}

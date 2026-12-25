<?php

namespace Tests\Feature;

use App\Gateway\IdentitySigner;
use App\Models\HsAudit;
use App\Models\HsDeployment;
use App\Models\HsSandbox;
use App\Models\HsScope;
use App\Models\HsServiceAccount;
use App\Models\HsSystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 端到端（不含真沙箱）：平台成员 → 一次性码 → cookie → nginx auth_request → 签名身份头；沙箱 SDK 通道。
 */
class GatewayFlowTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'identity-secret-for-test';

    private string $serviceToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform();
    }

    /** 企业 7：user 1 超管、user 2 管理员、user 3 员工（部门 30）、user 4 员工（部门 40） */
    private function fakePlatform(): void
    {
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_contains($url, '/api/v1/internal/admin-perm/effective')) {
                $uid = (int) ($r->data()['user_id'] ?? 0);
                $level = match ($uid) {
                    1 => 'super_admin', 2 => 'admin', default => 'employee'
                };

                return Http::response(['permission_level' => $level]);
            }
            if (str_contains($url, '/api/v1/org/members')) {
                $all = [
                    ['id' => 11, 'user_id' => 1, 'display_name' => '超管', 'permission_level' => 'super_admin', 'primary_dept_id' => 10, 'departments' => [['dept_id' => 10, 'dept_name' => '总经办']]],
                    ['id' => 12, 'user_id' => 2, 'display_name' => '管理员', 'permission_level' => 'admin', 'primary_dept_id' => 10, 'departments' => [['dept_id' => 10, 'dept_name' => '总经办']]],
                    ['id' => 13, 'user_id' => 3, 'display_name' => '安全员', 'permission_level' => 'employee', 'primary_dept_id' => 30, 'departments' => [['dept_id' => 30, 'dept_name' => '安环部']]],
                    ['id' => 14, 'user_id' => 4, 'display_name' => '车间工', 'permission_level' => 'employee', 'primary_dept_id' => 40, 'departments' => [['dept_id' => 40, 'dept_name' => '一车间']]],
                ];
                $kw = (string) ($r->data()['keyword'] ?? '');
                $items = $kw === '' ? $all : array_values(array_filter($all, fn ($m) => str_contains($m['display_name'], $kw)));

                return Http::response(['items' => $items, 'total' => count($items), 'page' => 1, 'page_size' => 100]);
            }
            if (str_contains($url, '/api/v1/org/depts/tree')) {
                return Http::response(['items' => [['id' => 10, 'name' => '总经办', 'children' => []], ['id' => 30, 'name' => '安环部', 'children' => []], ['id' => 40, 'name' => '一车间', 'children' => []]]]);
            }
            if (str_contains($url, '127.0.0.1:9310')) {
                return Http::response('ok');
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });
    }

    /** @return array<string, string> */
    private function ctx(int $userId, string $name = 'u'): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => (string) $userId, 'X-User-Name' => rawurlencode($name)];
    }

    private function deployedSystem(): HsSystem
    {
        $s = HsSystem::query()->create([
            'company_id' => 7, 'slug' => 'safety', 'name' => '安全管理系统', 'status' => 'deployed',
            'visibility' => ['all' => false, 'levels' => [], 'dept_ids' => [30], 'user_ids' => []],
            'manifest' => ['name' => '安全管理系统', 'slug' => 'safety', 'permissions' => [['key' => 'hazard.view']]],
        ]);
        $sb = HsSandbox::query()->create(['system_id' => $s->id, 'name' => 'hs-sys-safety', 'image' => 'i', 'cpus' => 1, 'memory_mb' => 512, 'pids_limit' => 64, 'network' => 'none', 'status' => 'running']);
        $dep = HsDeployment::query()->create(['system_id' => $s->id, 'label' => 'd1', 'source_path' => '/x', 'image' => 'i', 'cpus' => 1, 'memory_mb' => 512, 'pids_limit' => 64, 'sandbox_id' => $sb->id, 'status' => 'running']);
        $s->forceFill(['current_deployment_id' => $dep->id])->save();
        $minted = HsServiceAccount::mintToken('hs_safety');
        $this->serviceToken = $minted['token'];
        HsServiceAccount::query()->create(['system_id' => $s->id, 'account' => 'hs_safety', 'token_hash' => $minted['hash'], 'token_prefix' => $minted['prefix'], 'identity_secret' => self::SECRET]);
        foreach (HsScope::DEFAULT_ENABLED as $sc) {
            HsScope::query()->create(['system_id' => $s->id, 'scope' => $sc, 'enabled' => true]);
        }

        return $s->refresh();
    }

    public function test_full_enter_and_auth_request_flow(): void
    {
        $s = $this->deployedSystem();

        // 1. 安全员（部门 30，可见）要入场码
        $r = $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(3, '安全员'));
        $r->assertOk()->assertJsonPath('base_path', '/hs/safety');
        $enter = $r->json('enter_url');
        $this->assertStringStartsWith('/hs/safety/_hs/enter?code=', $enter);

        // 2. 没有 cookie 时 auth_request 401
        $this->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/api/hazards', 'X-Original-Method' => 'GET'])->assertStatus(401);

        // 3. 入场：302 + cookie
        $r2 = $this->get($enter);
        $r2->assertRedirect('/hs/safety/');
        $cookie = collect($r2->headers->getCookies())->first(fn ($c) => $c->getName() === 'hs_sess_safety');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/hs/safety', $cookie->getPath());
        $this->assertSame('strict', $cookie->getSameSite());

        // 4. 码只能用一次
        $this->get($enter)->assertStatus(401);

        // 5. auth_request 带 cookie：200 + 签名身份头 + 上游
        $r3 = $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/api/hazards?page=2', 'X-Original-Method' => 'GET']);
        $r3->assertOk();
        $this->assertSame('unix:/run/jdy2-hs/web/safety/app.sock', $r3->headers->get('X-HS-Upstream'));
        $this->assertSame('3', $r3->headers->get('X-HS-User'));
        $this->assertSame('7', $r3->headers->get('X-HS-Company'));
        $this->assertSame('employee', $r3->headers->get('X-HS-Level'));
        $this->assertSame('30', $r3->headers->get('X-HS-Depts'));
        $hdrs = [];
        foreach (IdentitySigner::HEADERS as $h) {
            $hdrs[$h] = (string) $r3->headers->get($h);
        }
        $this->assertTrue((new IdentitySigner)->verify(self::SECRET, $hdrs, 'GET', '/hs/safety/api/hazards?page=2', 300), '沙箱能用自己的密钥验签');

        // 6. 黑名单路径 403；别的系统的 cookie 不通
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/.env', 'X-Original-Method' => 'GET'])->assertStatus(403);
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/other/', 'X-Original-Method' => 'GET'])->assertStatus(404);

        // 7. 登出后 cookie 失效
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())->post('/hs/safety/_hs/logout')->assertOk();
        $this->withUnencryptedCookie('hs_sess_safety', $cookie->getValue())
            ->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/', 'X-Original-Method' => 'GET'])->assertStatus(401);

        $this->assertSame(['gw.session', 'gw.enter', 'gw.enter', 'gw.block'], HsAudit::query()->orderBy('id')->pluck('action')->all());
    }

    /** 2026-12-24：甲系统的人把地址写成 /hs/甲/.%2e/乙/_proto/，nginx 还原后给出乙系统的原型 */
    public function test_messy_address_cannot_reach_another_system(): void
    {
        $s = $this->deployedSystem();
        HsSystem::query()->create(['company_id' => 7, 'slug' => 'other-sys', 'name' => '乙', 'status' => 'prototyping', 'visibility' => ['all' => false, 'levels' => [], 'dept_ids' => [40], 'user_ids' => []]]);
        $enter = $this->get($this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(3, '安全员'))->json('enter_url'));
        $cookie = collect($enter->headers->getCookies())->first(fn ($c) => $c->getName() === 'hs_sess_safety')->getValue();
        $ask = fn (string $uri, array $h = []) => $this->withUnencryptedCookie('hs_sess_safety', $cookie)->get('/_hs/auth', $h + ['X-Original-URI' => $uri, 'X-Original-Method' => 'GET']);

        foreach (['.%2e', '%2e.', '.%2E', '%2e%2e', '%2E%2e', '..', '%252e%252e', '.%252e', '%25252e.', '..;', '..;x=1', '.%2e;', '..%3b', '.', '%2e', '.%5c..', '..%5c', '..\\'] as $dots) {
            $ask("/hs/safety/{$dots}/other-sys/_proto/index.html")->assertStatus(403);
        }
        foreach (['/hs/safety/x/.%2e/.%2e/other-sys/_proto/', '/hs/safety/_proto/.%2e/.%2e/other-sys/_proto/index.html', '/hs/safety/..%2fother-sys/_proto/', '/hs/safety/.%2e%2fother-sys/_proto/', '/hs/safety/%2e%2e%252fother-sys/',
            '/hs/safety//other-sys/', '/hs/safety/%2f/x', '/hs/safety/a%5cb', '/hs/safety/a%0ab', '/hs/safety/a%00b', '/hs/safety/a;b', '/hs/safety/.%2e', '/hs/safety/%2eenv', '/hs/safety/%252eenv', '/hs/safety/%76endor/x', '/hs/safety/%2567it/../x'] as $uri) {
            $ask($uri)->assertStatus(403);
        }
        // nginx 说挑中的是别的系统：拒绝；说的一致：放行
        $ask('/hs/safety/', ['X-HS-Slug' => 'other-sys'])->assertStatus(403);
        $ask('/hs/safety/', ['X-HS-Slug' => ''])->assertStatus(403);
        $ask('/hs/safety/', ['X-HS-Slug' => 'safety'])->assertOk();
        $ask('/hs/other-sys/_proto/')->assertStatus(401);

        // 正常地址不受影响，而且签名用的就是原文
        foreach (['/hs/safety', '/hs/safety/', '/hs/safety?a=1', '/hs/safety/api/hazards?q=../x;y%2F%2e%2e//', '/hs/safety/assets/index-a.b.c.js', '/hs/safety/files/%E9%9A%90%E6%82%A3%20%E8%A1%A8.pdf', '/hs/safety/files/100%25.pdf', '/hs/safety/files/a%23b%3Fc.pdf', '/hs/safety/api/x/a+b@c:d,e=f', '/hs/safety/_proto/', '/hs/safety/_proto/assets/index-abc.js'] as $uri) {
            $r = $ask($uri, ['X-HS-Slug' => 'safety'])->assertOk();
            if (! str_contains($uri, '_proto')) {
                $h = collect(IdentitySigner::HEADERS)->mapWithKeys(fn ($k) => [$k => (string) $r->headers->get($k)])->all();
                $this->assertTrue((new IdentitySigner)->verify(self::SECRET, $h, 'GET', $uri, 300), $uri);
            }
        }
    }

    public function test_invisible_member_cannot_get_code_and_menu_hides_system(): void
    {
        $s = $this->deployedSystem();
        $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(4))->assertStatus(403);
        $this->getJson('/api/v1/hardsys/menu', $this->ctx(4))->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/api/v1/hardsys/menu', $this->ctx(3))->assertOk()->assertJsonPath('items.0.slug', 'safety')->assertJsonPath('can_manage', false);
        $this->getJson('/api/v1/hardsys/menu', $this->ctx(1))->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('can_manage', true);
    }

    public function test_undeployed_system_denies_auth_with_503(): void
    {
        $s = $this->deployedSystem();
        $s->forceFill(['status' => 'disabled', 'current_deployment_id' => null])->save();
        $this->get('/_hs/auth', ['X-Original-URI' => '/hs/safety/', 'X-Original-Method' => 'GET'])->assertStatus(503);
        $this->postJson("/api/v1/hardsys/systems/{$s->id}/session", [], $this->ctx(1))->assertStatus(409);
    }

    public function test_sdk_channel_requires_token_and_scope_and_audits(): void
    {
        $s = $this->deployedSystem();
        $this->getJson('/internal/v1/whoami')->assertStatus(401);
        $this->getJson('/internal/v1/whoami', ['Authorization' => 'Bearer hs_safety.bogus'])->assertStatus(401);

        $auth = ['Authorization' => 'Bearer '.$this->serviceToken, 'X-HS-On-Behalf' => '3'];
        $this->getJson('/internal/v1/whoami', $auth)->assertOk()->assertJsonPath('system.slug', 'safety')->assertJsonPath('system.company_id', 7);

        $r = $this->getJson('/internal/v1/users?keyword=安全', $auth);
        $r->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.user_id', 3);
        $this->assertArrayNotHasKey('mobile', $r->json('items.0'), '手机号不出网关');

        $this->getJson('/internal/v1/org/tree', $auth)->assertOk()->assertJsonCount(3, 'items');

        $p = $this->getJson('/internal/v1/perms/resolve?user_id=1', $auth);
        $p->assertOk()->assertJsonPath('user.level', 'super_admin');
        $this->assertSame(['hazard.view' => 'all'], $p->json('permissions'), '权限点 key 含点号，不能用 assertJsonPath');

        // 关掉 scope → 403，且有审计
        HsScope::query()->where('system_id', $s->id)->where('scope', 'platform.users.read')->update(['enabled' => false]);
        $this->getJson('/internal/v1/users?keyword=x', $auth)->assertStatus(403)->assertJsonPath('scope', 'platform.users.read');

        $this->assertSame('denied', HsAudit::query()->where('action', 'sdk.users.search')->orderByDesc('id')->value('result'));
        $this->assertSame(2, HsAudit::query()->where('action', 'sdk.auth')->where('result', 'denied')->count(), '无 token / 错 token 各一条');
        $this->assertSame(7, HsAudit::query()->where('action', 'sdk.users.search')->where('result', 'ok')->value('company_id'));
    }

    /** 公共能力（站内信 / 审批）：签名已定、实现未接 —— 没开 scope 403，开了 scope 校参后 501，都有审计 */
    public function test_sdk_pending_capabilities_return_501_behind_scope(): void
    {
        $s = $this->deployedSystem();
        $auth = ['Authorization' => 'Bearer '.$this->serviceToken, 'X-HS-On-Behalf' => '3'];
        $msg = ['user_ids' => [1, 3], 'title' => '隐患整改通知', 'content' => '请在 3 日内整改', 'link' => '/hazards/12'];

        // 默认没开 → 403
        $this->postJson('/internal/v1/notify', $msg, $auth)->assertStatus(403)->assertJsonPath('code', 'HS_SCOPE_DENIED')->assertJsonPath('scope', 'platform.messages.send');

        foreach (['platform.messages.send', 'platform.workflow.start', 'platform.workflow.tasks'] as $scope) {
            HsScope::query()->updateOrCreate(['system_id' => $s->id, 'scope' => $scope], ['enabled' => true]);
        }
        $this->postJson('/internal/v1/notify', $msg, $auth)->assertStatus(501)->assertJsonPath('code', 'HS_NOT_IMPLEMENTED')->assertJsonPath('scope', 'platform.messages.send');
        $this->postJson('/internal/v1/notify', ['title' => 'x'], $auth)->assertStatus(422)->assertJsonPath('code', 'HS_INVALID');
        $this->postJson('/internal/v1/approvals/start', ['flow_key' => 'hazard_review', 'payload' => ['id' => 12], 'applicant_id' => 3], $auth)->assertStatus(501);
        $this->getJson('/internal/v1/approvals/tasks?user_id=3&status=todo', $auth)->assertStatus(501)->assertJsonPath('scope', 'platform.workflow.tasks');
        $this->postJson('/internal/v1/approvals/tasks/T-1/act', ['action' => 'approve', 'comment' => '同意'], $auth)->assertStatus(501);
        $this->postJson('/internal/v1/approvals/tasks/T-1/act', ['action' => 'delete'], $auth)->assertStatus(422);

        $this->assertSame(1, HsAudit::query()->where('action', 'sdk.notify')->where('result', 'denied')->count());
        $this->assertSame(1, HsAudit::query()->where('action', 'sdk.notify')->where('result', 'not_implemented')->count());
        $this->assertSame(1, HsAudit::query()->where('action', 'sdk.approvals.act')->where('result', 'not_implemented')->count());
    }

    public function test_admin_api_is_company_scoped_and_admin_only(): void
    {
        $this->getJson('/api/v1/hardsys/systems')->assertStatus(401);
        $this->getJson('/api/v1/hardsys/systems', $this->ctx(3))->assertStatus(403);

        $r = $this->postJson('/api/v1/hardsys/systems', ['slug' => 'erp', 'name' => 'ERP'], $this->ctx(2));
        $r->assertCreated()->assertJsonPath('slug', 'erp')->assertJsonPath('deployed', false);
        $id = $r->json('id');

        $this->putJson("/api/v1/hardsys/systems/{$id}/visibility", ['all' => false, 'levels' => ['employee'], 'dept_ids' => [40]], $this->ctx(2))
            ->assertOk()->assertJsonPath('visibility.dept_ids.0', 40);
        $this->putJson("/api/v1/hardsys/systems/{$id}/scopes", ['scopes' => ['platform.users.read']], $this->ctx(2))->assertOk();
        $this->assertSame(['platform.users.read'], HsScope::query()->where('system_id', $id)->where('enabled', true)->pluck('scope')->all());

        // 别的企业看不到
        $this->getJson("/api/v1/hardsys/systems/{$id}", ['X-Company-Id' => '8', 'X-User-Id' => '1'])->assertStatus(404);
        $this->getJson('/api/v1/hardsys/systems', $this->ctx(1))->assertOk()->assertJsonCount(1, 'items');

        $this->postJson('/api/v1/hardsys/systems', ['slug' => 'Bad Slug', 'name' => 'x'], $this->ctx(2))->assertStatus(422);

        // 工作区清单：目录不存在时是空数组，不报错；普通成员拿不到
        $this->getJson('/api/v1/hardsys/workspaces', $this->ctx(2))->assertOk()->assertJsonPath('items', []);
        $this->getJson('/api/v1/hardsys/workspaces', $this->ctx(3))->assertStatus(403);

        // bridge token 配置后必须带
        config(['hardsys.bridge_token' => 'bt']);
        $this->getJson('/api/v1/hardsys/me', $this->ctx(1))->assertStatus(403);
        $this->getJson('/api/v1/hardsys/me', $this->ctx(1) + ['X-HS-Bridge-Token' => 'bt'])->assertOk()->assertJsonPath('can_manage', true);
    }
}

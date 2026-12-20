<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 委托第二批 W2（F §5 第 13 条）：effective-access 端到端——网关真实转发到一个**真实运行的 company-service**
 * （带 overlay 的 Jdy2DelegationScopeGuard + 影子成员登记表），看 company 按委托范围应答、网关据此放行 / 拒绝表单数据。
 * users / partner / forms 仍是假的（它们不是这条链路要测的东西）。
 *
 * 默认跳过。跑法（服务器 /tmp 副本，命令全文见 product/partner-handoff/W2.md 第 2 节）：
 *   1. company-service 副本用 sqlite 临时库 migrate，插一条影子成员：company 12 / user 5 / delegation 77 / production，
 *      范围 = 系统 3 栏目 31 [view, update]；
 *   2. php -S 127.0.0.1:19207 -t public 起 company 副本；
 *   3. JDY2_E2E_COMPANY_URL=http://127.0.0.1:19207 php vendor/bin/phpunit tests/Feature/Jdy2DelegationEffectiveAccessE2ETest.php
 */
class Jdy2DelegationEffectiveAccessE2ETest extends TestCase
{
    private const AUTH = ['Authorization' => 'Bearer 9|delegate-e2e', 'Accept' => 'application/json'];

    private string $companyUrl = '';

    private int $delegationId = 77;

    /** @var list<ClientRequest> */
    private array $calls = [];

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyUrl = rtrim((string) getenv('JDY2_E2E_COMPANY_URL'), '/');
        if ($this->companyUrl === '') {
            $this->markTestSkipped('需要真实运行的 company-service：设置 JDY2_E2E_COMPANY_URL');
        }
        GatewayIdentity::flushMemo();
        Cache::flush();
        $spool = sys_get_temp_dir().'/jdy2-dlg-e2e-spool-'.getmypid();
        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => $this->companyUrl,
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.rules_url' => 'http://rules.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.billing_url' => 'http://billing.stub',
            'atomic.oss_url' => 'http://oss.stub',
            'atomic.billing_enforce' => false,
            'jdy2_guard.me_cache_ttl' => 0,
            'jdy2_guard.me_negative_ttl' => 0,
            'jdy2_guard.internal_service_token' => (string) (getenv('JDY2_E2E_INTERNAL_TOKEN') ?: 'e2e-tok'),
            'jdy2_delegation.partner_url' => 'http://partner.stub',
            'jdy2_delegation.partner_internal_token' => 'p-int',
            'jdy2_delegation.spool_dir' => $spool,
            'jdy2_delegation.active_store_dir' => $spool.'-active',
        ]);
        Http::fake(function (ClientRequest $request) {
            $this->calls[] = $request;
            $url = $request->url();
            if (str_starts_with($url, $this->companyUrl)) {
                return null; // 真发给 company-service
            }
            if (str_contains($url, 'users.stub') && str_contains($url, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'u', 'identity' => '企业成员', 'company_status' => 'active',
                    'delegate' => ['delegation_id' => $this->delegationId, 'delegation_no' => 'WT', 'real_user_id' => 5, 'partner_subject_id' => 5,
                        'target_company_id' => 12, 'mode' => 'production', 'role' => 'data_operator', 'scope_version' => 1]], 200);
            }
            if (str_contains($url, 'partner.stub/api/v1/internal/partner/delegate-context')) {
                // partner 认为范围是栏目 31、35；company 的影子成员登记只有 31 —— 模拟两边不一致，看 company 这道闸
                return Http::response(['code' => 'OK', 'data' => [
                    'valid' => true, 'delegation_id' => $this->delegationId, 'mode' => 'production', 'target_company_id' => 12, 'scope_version' => 1,
                    'scopes' => ['data' => ['systems' => [['system_id' => 3, 'columns' => [
                        ['column_id' => 31, 'ops' => ['view', 'update']], ['column_id' => 35, 'ops' => ['view']],
                    ]]]], 'build' => ['systems' => [], 'objects' => []], 'sensitive_fields' => []],
                ]], 200);
            }
            if (str_contains($url, 'partner.stub')) {
                return Http::response(['code' => 'OK', 'data' => ['locks' => []]], 200);
            }
            if (str_contains($url, '/internal/jdy2/forms/definition-scope')) {
                $def = (int) ($request->data()['definition_id'] ?? 0);

                return Http::response(['system_id' => 3, 'column_id' => $def === 905 ? 35 : 31], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/designer/definitions')) {
                return Http::response(['schema' => ['fieldSchema' => []]], 200);
            }
            if (str_contains($url, 'forms.stub/api/v1/forms/instances')) {
                return Http::response(['mongo_instance_id' => str_repeat('a', 24), 'root_values' => ['f_name' => '张三']], 200);
            }

            return Http::response(['ok' => true], 200);
        });
    }

    protected function tearDown(): void
    {
        $spool = sys_get_temp_dir().'/jdy2-dlg-e2e-spool-'.getmypid();
        foreach ([$spool, $spool.'-active'] as $d) {
            @array_map('unlink', glob($d.'/*') ?: []);
            @rmdir($d);
        }
        parent::tearDown();
    }

    /** @return list<ClientRequest> */
    private function callsTo(string $needle): array
    {
        return array_values(array_filter($this->calls, static fn (ClientRequest $r) => str_contains($r->url(), $needle)));
    }

    public function test_effective_access_answered_by_real_company_service(): void
    {
        // 范围内：company 按影子成员登记的操作回答（不读客户的发布配置）
        $res = $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/31/publish/effective-access')->assertOk();
        $this->assertTrue($res->json('can_read'));
        $this->assertTrue($res->json('can_mutate'));
        $this->assertFalse($res->json('can_create'));
        $this->assertFalse($res->json('is_super_admin'));
        $this->assertSame('manage_all', $res->json('data_scope'));

        // partner 给了、company 没登记的栏目：网关放过，company 拦下 403
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/35/publish/effective-access')
            ->assertStatus(403)->assertJson(['code' => 'DELEGATE_OUT_OF_SCOPE']);
    }

    public function test_form_data_follows_company_answer(): void
    {
        $iid = str_repeat('a', 24);
        // 栏目 31：company 放行 → 转发 forms，带委托数据权限头
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=900&mongo_instance_id='.$iid)->assertOk();
        $f = $this->callsTo('forms.stub/api/v1/forms/instances/detail');
        $this->assertCount(1, $f);
        $this->assertSame(['1'], $f[0]->header('X-Form-Can-Read'));
        $this->assertSame(['77'], $f[0]->header('X-Delegate-Id'));

        // 栏目 35：company 回 403 → 网关在转发 forms 之前就返回 403
        $this->calls = [];
        $this->withHeaders(self::AUTH)->getJson('/api/v1/forms/instances/detail?definition_id=905&mongo_instance_id='.$iid)->assertStatus(403);
        $this->assertSame([], $this->callsTo('forms.stub/api/v1/forms/instances/detail'));
        $this->assertCount(1, $this->callsTo('/columns/35/publish/effective-access'));
    }

    public function test_unregistered_delegation_is_rejected_by_company(): void
    {
        // 委托单号对不上影子成员登记（例如 partner 那边已换人 / company 已移除）：company 403，头本身不能提权
        $this->delegationId = 78;
        $this->withHeaders(self::AUTH)->getJson('/api/v1/system-apps/3/columns/31/publish/effective-access')
            ->assertStatus(403)->assertJson(['code' => 'DELEGATE_CONTEXT_INVALID']);
    }
}

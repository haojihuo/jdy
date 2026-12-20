<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 走查问题（product/fix-handoff/OB-走查问题.md）：
 *  1. 审批单据带上自己的栏目名，没有搭建权限的人也看得到；搭建接口照旧 403，不带出别的栏目。
 *  2. 平台管理员能看客户上传的转账回单；只读、只有回单、别的企业和普通成员不行。
 */
class Jdy2WalkFixesGatewayTest extends TestCase
{
    /** @var list<ClientRequest> */
    private array $calls = [];

    private string $identity = '员工';

    private bool $platform = false;

    private int $company = 12;

    private string $domain = 'billing-receipt';

    private bool $columnsDown = false;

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
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub',
            'atomic.workflow_url' => 'http://workflow.stub', 'atomic.oss_url' => 'http://oss.stub', 'oss.raw_token' => 'rt',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_log.enabled' => false, 'jdy2_ops.enforce' => 'off',
            'jdy2_dataplane.oss_ownership_guard' => 'enforce',
        ]);
        Http::fake(function (ClientRequest $r) {
            $this->calls[] = $r;
            $u = $r->url();
            if (str_contains($u, '/auth/me')) {
                return Http::response(['user_id' => 5, 'company_id' => $this->company, 'username' => 'u', 'identity' => $this->identity, 'company_status' => 'active']);
            }
            if (str_contains($u, '/companies/me/subscription')) {
                return Http::response(['is_platform' => $this->platform, 'readonly' => false, 'status' => 'active', 'exempt' => true]);
            }
            if (str_contains($u, '/admin-perm/effective')) {
                return Http::response(['permission_level' => 'employee', 'perm_keys' => []]);
            }
            if (str_contains($u, '/system-apps/designable')) {
                return Http::response(['items' => []]);
            }
            if (str_contains($u, '/form-designer/maintain-access')) {
                return Http::response(['access' => 'none']);
            }
            if (preg_match('#company\.stub/api/v1/system-apps/(\d+)/columns$#', $u, $m)) {
                return $this->columnsDown ? Http::response([], 500)
                    : Http::response([['id' => 7, 'name' => '销售单'.$m[1], 'node_type' => 'form'], ['id' => 8, 'name' => '机密栏目', 'node_type' => 'form']]);
            }
            if (str_contains($u, 'workflow.stub') && str_contains($u, '/tasks/mine')) {
                return Http::response(['items' => [
                    ['id' => 1, 'instance_id' => 3, 'system_id' => 4, 'column_id' => 7, 'form_instance_id' => 'abc', 'form_data' => (object) []],
                    ['id' => 2, 'instance_id' => 9, 'system_id' => 4, 'column_id' => 99, 'form_instance_id' => 'def'],
                ]]);
            }
            if (str_contains($u, 'workflow.stub') && str_contains($u, '/instances/mine')) {
                return Http::response(['items' => []]);
            }
            if (str_contains($u, 'workflow.stub') && str_contains($u, '/instances/3')) {
                return Http::response(['id' => 3, 'system_id' => 4, 'column_id' => 7, 'form_instance_id' => 'abc']);
            }
            if (str_contains($u, 'workflow.stub')) {
                return Http::response(['message' => 'forbidden', 'system_id' => 4, 'column_id' => 8], 403);
            }
            if (str_contains($u, 'oss.stub') && str_ends_with($u, '/owner')) {
                return Http::response(['found' => true, 'enterprise_id' => 33, 'biz_domain' => $this->domain]);
            }
            if (str_contains($u, 'oss.stub')) {
                return Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']);
            }

            return Http::response([], 404);
        });
    }

    private function who(): self
    {
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->calls = [];

        return $this->withHeaders(['Authorization' => 'Bearer 1|walk', 'Accept' => 'application/json']);
    }

    private function sent(string $needle): array
    {
        return array_values(array_filter($this->calls, fn (ClientRequest $r) => str_contains($r->url(), $needle)));
    }

    public function test_employee_sees_column_name_of_own_approvals_only(): void
    {
        $r = $this->who()->getJson('/api/v1/approval-runtime/tasks/mine?system_ids=4')->assertOk()->assertJsonPath('items.0.column_name', '销售单4');
        $this->assertArrayNotHasKey('column_name', $r->json('items.1'), '对不上的栏目不编名字');
        $this->assertStringNotContainsString('机密栏目', json_encode($r->json(), JSON_UNESCAPED_UNICODE), '没有单据的栏目名不带出去');
        $this->assertSame('12', $this->sent('/system-apps/4/columns')[0]->header('X-Company-Id')[0]);

        $this->getJson('/api/v1/approval-runtime/instances/3?system_id=4')->assertOk()->assertJsonPath('column_name', '销售单4');
        $this->assertCount(1, $this->sent('/system-apps/4/columns'), '一分钟内同一个系统只问一次');

        // 别人的单子：审批服务拒绝了，这里不补任何东西；搭建接口照旧 403
        $this->assertStringNotContainsString('机密', (string) $this->getJson('/api/v1/approval-runtime/instances/77?system_id=4')->assertStatus(403)->getContent());
        $this->getJson('/api/v1/system-apps/4/columns')->assertStatus(403);
    }

    public function test_approval_list_survives_when_names_are_unavailable(): void
    {
        $this->columnsDown = true;
        $r = $this->who()->getJson('/api/v1/approval-runtime/tasks/mine?system_ids=4')->assertOk();
        $this->assertCount(2, $r->json('items'));
        $this->assertArrayNotHasKey('column_name', $r->json('items.0'));
        $this->getJson('/api/v1/approval-runtime/instances/mine?system_ids=4')->assertOk()->assertExactJson(['items' => []]);
    }

    public function test_platform_admin_reads_customer_transfer_receipt(): void
    {
        [$this->company, $this->platform, $this->identity] = [1, true, '管理员'];
        $this->assertSame('PNGDATA', $this->who()->get('/api/v1/oss/files/501/raw')->assertOk()->getContent());
        $raw = $this->sent('/files/501/raw')[0];
        $this->assertFalse($raw->hasHeader('X-Company-Id'), '跨企业读时不带本企业号，否则 oss-service 第二道会挡');

        // 只读原文件：换临时地址、删除、看别类文件都不放行
        $this->who()->postJson('/api/v1/oss/files/501/temporary-url')->assertStatus(404);
        $this->who()->deleteJson('/api/v1/oss/files/501')->assertStatus(404);
        $this->domain = 'company-contract';
        $this->who()->get('/api/v1/oss/files/502/raw')->assertStatus(404);
        $this->domain = 'billing-receipt';
        config(['jdy2_dataplane.oss_platform_receipt_read' => false]);
        $this->who()->get('/api/v1/oss/files/501/raw')->assertStatus(404);
    }

    public function test_others_cannot_read_transfer_receipt(): void
    {
        [$this->company, $this->platform, $this->identity] = [1, true, '员工'];
        $this->who()->get('/api/v1/oss/files/501/raw')->assertStatus(404); // 平台普通成员
        [$this->company, $this->platform, $this->identity] = [12, false, '企业超级管理员'];
        $this->who()->get('/api/v1/oss/files/501/raw')->assertStatus(404); // 别的企业
        $this->assertSame([], $this->sent('/files/501/raw'));
    }
}

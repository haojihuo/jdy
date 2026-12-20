<?php

namespace Tests\Modules\CustomerOps;

use Illuminate\Support\Facades\DB;
use Tests\Modules\Delegation\DelegationTestCase;

/** Y2 客户运维动作：custops → partner「撤销服务商授权」内部接口（routes/modules/customer_ops.php） */
class CustomerOpsInternalTest extends DelegationTestCase
{
    private const P = '/api/v1/internal/partner/customer-ops';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_ops.token' => 'ops-token-test']);
        $this->fakeBilling();
    }

    private function h(): array
    {
        return ['X-Custops-Ops-Token' => 'ops-token-test', 'Idempotency-Key' => 'cs-ops-9', 'X-Service-Name' => 'custops-service'];
    }

    public function test_token_required(): void
    {
        $this->getJson(self::P.'/companies/500/delegations')->assertStatus(403)->assertJsonPath('code', 'CUSTOPS_OPS_FORBIDDEN');
        $this->getJson(self::P.'/companies/500/delegations', ['X-Custops-Ops-Token' => 'nope'])->assertStatus(403);
        // 本服务原有的内部口令不放行
        $this->getJson(self::P.'/companies/500/delegations', $this->internal())->assertStatus(403);
        $this->getJson(self::P.'/companies/500/delegations', $this->h())->assertOk();
        config(['customer_ops.token' => '']);
        $this->getJson(self::P.'/companies/500/delegations', $this->h())->assertStatus(403);
    }

    public function test_list_and_terminate_in_progress_delegation(): void
    {
        $id = $this->accepted();
        $draft = (int) $this->draft()['id'];
        $items = $this->getJson(self::P.'/companies/500/delegations', $this->h())->assertOk()->json('data.items');
        $this->assertSame([$id], array_column($items, 'id'), '草稿不列');
        $this->assertTrue($items[0]['terminable']);
        $this->assertSame([], $this->getJson(self::P.'/companies/800/delegations', $this->h())->assertOk()->json('data.items'));

        // 别的企业的委托单：404（不泄露存在）
        $this->postJson(self::P."/delegations/$id/terminate", ['company_id' => 800, 'reason' => '违规'], $this->h())->assertStatus(404);
        $this->postJson(self::P."/delegations/$id/terminate", ['company_id' => 500], $this->h())->assertStatus(422);

        $r = $this->postJson(self::P."/delegations/$id/terminate", ['company_id' => 500, 'reason' => '客户申请撤销', 'operator_user_id' => 901, 'ops_request_id' => 7], $this->h())
            ->assertOk()->json('data');
        $this->assertSame(['TERMINATED', false], [$r['status'], $r['already']]);
        $row = DB::table('dlg_delegations')->where('id', $id)->first();
        $this->assertSame('PLATFORM', $row->terminated_by);
        $this->assertStringContainsString('平台运维单 #7', (string) $row->terminated_reason);
        // 伙伴员工的委托上下文失效
        $this->assertFalse((bool) $this->ctx($id, 61, 500)['valid']);

        // 重放（上次结果未知）：幂等成功
        $this->postJson(self::P."/delegations/$id/terminate", ['company_id' => 500, 'reason' => '客户申请撤销'], $this->h())->assertOk()->assertJsonPath('data.already', true);
        $this->assertSame([], $this->getJson(self::P.'/companies/500/delegations', $this->h())->assertOk()->json('data.items'));
        $this->assertSame('DRAFT', $this->st($draft));
    }

    public function test_terminate_pending_accept_and_publishing_guard(): void
    {
        $id = $this->sent();
        $this->postJson(self::P."/delegations/$id/terminate", ['company_id' => 500, 'reason' => '客户申请撤销'], $this->h())->assertOk()->assertJsonPath('data.status', 'TERMINATED');

        $id2 = $this->accepted();
        DB::table('dlg_delegations')->where('id', $id2)->update(['status' => 'PUBLISHING']);
        $this->postJson(self::P."/delegations/$id2/terminate", ['company_id' => 500, 'reason' => '客户申请撤销'], $this->h())
            ->assertStatus(409)->assertJsonPath('code', 'OPS_DELEGATION_PUBLISHING');
        $this->assertSame('PUBLISHING', $this->st($id2));
    }
}

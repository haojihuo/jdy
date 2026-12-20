<?php

namespace Tests\Modules\Delegation;

use App\Modules\Delegation\Services\DesignLocks;
use Illuminate\Support\Facades\DB;

/** 搭建类委托：沙箱准备、设计锁、提交快照、审核、发布、全员上线、回滚返工；审核人试填 */
class BuildDelegationTest extends DelegationTestCase
{
    private function modifyScope(): array
    {
        return ['systems' => [['system_id' => 21, 'system_name' => '采购', 'mode' => 'modify']], 'objects' => ['publish_config' => true, 'ai_studio' => true]];
    }

    public function test_build_flow_with_sandbox(): void
    {
        $id = $this->accepted(['types' => ['modify'], 'scope' => $this->modifyScope()], [['user_id' => 61, 'role' => 'lead'], ['user_id' => 62, 'role' => 'builder']]);
        $this->assertSame('PREPARING', $this->st($id));
        $this->assertSame(['create:500:21'], $this->sandbox->calls);
        // G 在克隆成功后上锁（这里模拟 G 调用）
        app(DesignLocks::class)->lock($id, 500, [21]);
        $this->assertTrue(app(DesignLocks::class)->isLocked(500, 21));
        $this->getJson('/api/v1/internal/partner/design-locks?company_id=500', $this->internal())->assertOk()->assertJsonPath('data.locks.0.system_id', 21);
        // 另一张单不能锁同一个系统
        $this->assertSame([['system_id' => 21, 'delegation_id' => $id]], app(DesignLocks::class)->lock($id + 100, 500, [21])['conflicts']);

        // 沙箱就绪 → READY；授权推到沙箱企业，不推生产
        $this->sandbox->state = 'READY';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame('READY', $this->st($id));
        $g = $this->lastGrants('sandbox');
        $this->assertSame(9001, $g['company_id']);
        $this->assertNull($this->lastGrants('production'));
        $c = $this->ctx($id, 62, 9001);
        $this->assertTrue($c['valid']);
        $this->assertSame('sandbox', $c['mode']);
        $this->assertSame([['system_id' => 21, 'mode' => 'modify']], $c['scopes']['build']['systems']);
        $this->assertTrue($c['scopes']['build']['objects']['ai_studio']);
        $this->assertFalse($c['scopes']['build']['objects']['data_factory']);
        // 搭建委托不能进客户生产
        $this->assertFalse($this->ctx($id, 61, 500)['valid']);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'production'], $this->gw(600, 61))->assertStatus(403);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/enter", ['target' => 'sandbox'], $this->gw(600, 62, 'member'))->assertOk();

        $this->postJson('/api/v1/internal/partner/delegation-sessions', ['event' => 'issued', 'delegation_id' => $id, 'user_id' => 62, 'token_id' => 3, 'target_kind' => 'sandbox'], $this->internal());
        $this->postJson("/api/v1/partner/delegations/workbench/$id/submit", ['note' => 'v1'], $this->gw(600, 61))->assertOk();
        $sid = (int) DB::table('dlg_submissions')->where('delegation_id', $id)->value('id');
        $this->assertContains('snapshot:'.$sid, $this->sandbox->calls);
        // 审核期：伙伴失效，审核人 52 可以进沙箱试填（AI 记客户）
        $this->assertFalse($this->ctx($id, 62, 9001)['valid']);
        $rc = $this->ctx($id, 52, 9001);
        $this->assertTrue($rc['valid']);
        $this->assertSame(500, $rc['payer_company_id']);
        $this->postJson("/api/v1/partner/delegations/customer/$id/preview/enter", [], $this->gw(500, 52, 'member'))->assertOk();
        $this->postJson("/api/v1/partner/delegations/customer/$id/preview/enter", [], $this->gw(500, 50))->assertStatus(403);

        $this->postJson("/api/v1/partner/delegations/customer/$id/submissions/$sid/approve", [], $this->gw(500, 52, 'member'))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->postJson("/api/v1/partner/delegations/customer/$id/publish", ['options' => ['gray_release' => true]], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'PUBLISHING');
        $this->sandbox->state = 'PUBLISHED';
        $this->artisan('delegation:tick')->assertSuccessful();
        $this->assertSame('PUBLISHED', $this->st($id));
        $this->assertFalse(app(DesignLocks::class)->isLocked(500, 21));
        $this->assertSame(1, DB::table('pt_events')->where('type', 'delegation.published')->count());
        $this->postJson("/api/v1/partner/delegations/customer/$id/go-live", [], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'ACCEPTANCE');

        // 验收期内回滚 → ROLLED_BACK，重新上锁，伙伴可返工
        $this->postJson("/api/v1/partner/delegations/customer/$id/rollback", [], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'ROLLED_BACK');
        $this->assertTrue(app(DesignLocks::class)->isLocked(500, 21));
        $this->assertTrue($this->ctx($id, 62, 9001)['valid']);

        // 终止：解锁、收回
        $this->postJson("/api/v1/partner/delegations/customer/$id/terminate", ['reason' => '换人做'], $this->gw(500, 50))->assertOk();
        $this->assertFalse(app(DesignLocks::class)->isLocked(500, 21));
        $this->assertFalse($this->ctx($id, 62, 9001)['valid']);
    }

    public function test_prepare_failure_and_retry(): void
    {
        $id = $this->accepted(['types' => ['build_new'], 'scope' => []], [['user_id' => 61, 'role' => 'lead']]);
        $this->sandbox->state = 'FAILED';
        $this->artisan('delegation:tick');
        $this->assertSame('PREPARE_FAILED', $this->st($id));
        $this->postJson("/api/v1/partner/delegations/customer/$id/retry-prepare", [], $this->gw(500, 50))->assertOk()->assertJsonPath('data.status', 'PREPARING');
    }

    public function test_admin_force_unlock_and_platform_terminate(): void
    {
        $id = $this->accepted(['types' => ['modify'], 'scope' => $this->modifyScope()], [['user_id' => 61, 'role' => 'lead']]);
        app(DesignLocks::class)->lock($id, 500, [21]);
        $locks = $this->getJson('/api/v1/partner/admin/delegations/design-locks', $this->admin())->assertOk()->json('data.items');
        $this->assertSame(21, $locks[0]['system_id']);
        $this->getJson('/api/v1/partner/admin/delegations/design-locks', $this->gw(500, 50))->assertStatus(403);
        $this->postJson('/api/v1/partner/admin/delegations/design-locks/'.$locks[0]['id'].'/force-unlock', ['reason' => '客户紧急改表'], $this->admin())->assertOk();
        $this->assertFalse(app(DesignLocks::class)->isLocked(500, 21));
        $this->postJson("/api/v1/partner/admin/delegations/$id/terminate", ['reason' => '违规'], $this->admin())->assertOk()->assertJsonPath('data.status', 'TERMINATED');
        $this->assertSame('PLATFORM', DB::table('dlg_delegations')->where('id', $id)->value('terminated_by'));
    }
}

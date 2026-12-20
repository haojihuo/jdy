<?php

namespace Tests\Modules\Sandbox;

use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Sandbox\Contracts\SandboxGateway;
use Illuminate\Support\Facades\DB;
use Mockery;

/** /api/v1/partner/sandbox/** 与 /api/v1/partner/admin/sandbox/**：权限、跨企业、开关、双人审核 */
final class SandboxApiTest extends SandboxTestCase
{
    private const BASE = '/api/v1/partner/sandbox/delegations/7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->delegation();
        $this->submission();
        $this->readySandbox();
        $this->svc()->snapshotForReview(7, 1);
        // F 的委托服务：只验证它把调用转给 G（F 自己的状态机由 F 的测试覆盖）
        $dlg = Mockery::mock(DelegationService::class);
        $dlg->shouldReceive('find')->andReturnUsing(fn (int $id) => DB::table('dlg_delegations')->where('id', $id)->first());
        $dlg->shouldReceive('publish')->andReturnUsing(function (object $d, int $uid, array $o) {
            app(SandboxGateway::class)->publish((int) $d->id, 1, ['hidden_fields_mode' => $o['hidden_fields_mode'], 'gray_release' => $o['gray_release']]);

            return $d;
        });
        $dlg->shouldReceive('rollbackPublish')->andReturnUsing(function (object $d) {
            app(SandboxGateway::class)->rollback((int) $d->id);

            return $d;
        });
        $this->app->instance(DelegationService::class, $dlg);
    }

    public function test_gateway_token_required(): void
    {
        $this->getJson(self::BASE.'/status')->assertStatus(403);
        $this->getJson(self::BASE.'/status', ['X-Partner-Gateway-Token' => 'bad', 'X-Company-Id' => '10', 'X-User-Id' => '11'])->assertStatus(403);
    }

    public function test_view_permissions_and_cross_company(): void
    {
        $this->getJson(self::BASE.'/status', $this->gw(self::CUSTOMER, 11))->assertOk()->assertJsonPath('data.state', 'READY');
        $this->getJson(self::BASE.'/submissions/1/review', $this->gw(self::CUSTOMER, 12, 'member'))->assertOk()->assertJsonPath('data.status', 'READY')->assertJsonPath('data.tree.0.key', 'sys:5');
        $this->getJson(self::BASE.'/submissions/1/review', $this->gw(self::PARTNER, 21, 'member'))->assertOk();
        // 客户普通成员（不是审核人）
        $this->getJson(self::BASE.'/submissions/1/review', $this->gw(self::CUSTOMER, 13, 'member'))->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        // 伙伴企业里不相干的员工
        $this->getJson(self::BASE.'/status', $this->gw(self::PARTNER, 22, 'member'))->assertStatus(403);
        // 不相干的企业：404，不暴露委托单存在
        $this->getJson(self::BASE.'/status', $this->gw(99, 11))->assertStatus(404);
        $this->getJson('/api/v1/partner/sandbox/delegations/999/status', $this->gw(self::CUSTOMER, 11))->assertStatus(404);
        // 别的委托单的提交号
        $this->getJson(self::BASE.'/submissions/2/review', $this->gw(self::CUSTOMER, 11))->assertStatus(404);
        // 委托会话（伙伴员工以委托身份进了客户企业）一律拒绝
        $this->getJson(self::BASE.'/status', $this->gw(self::CUSTOMER, 11) + ['X-Delegate-Id' => '7', 'X-Real-User-Id' => '21'])->assertStatus(403);
    }

    public function test_publish_and_rollback_only_customer_super_admin(): void
    {
        $body = ['hidden_fields_mode' => 'hide', 'gray_release' => true, 'field_overrides' => ['field:9/fld_4' => 'remove']];
        $this->postJson(self::BASE.'/submissions/1/publish', $body, $this->gw(self::CUSTOMER, 12, 'member'))->assertStatus(403);
        $this->postJson(self::BASE.'/submissions/1/publish', $body, $this->gw(self::PARTNER, 21, 'super_admin'))->assertStatus(403);
        $this->getJson(self::BASE.'/submissions/1/precheck', $this->gw(self::CUSTOMER, 12, 'member'))->assertStatus(403);
        $this->postJson(self::BASE.'/submissions/1/publish', ['hidden_fields_mode' => 'drop'], $this->gw(self::CUSTOMER, 11))->assertStatus(422);

        $this->getJson(self::BASE.'/submissions/1/precheck', $this->gw(self::CUSTOMER, 11))->assertOk()->assertJsonPath('data.ok', true);
        $r = $this->postJson(self::BASE.'/submissions/1/publish', $body, $this->gw(self::CUSTOMER, 11))->assertOk()->json('data');
        $task = $this->up->tasks[$r['task_id']];
        $this->assertSame(['field:9/fld_4' => 'remove'], $task['payload']['options']['field_overrides'], '暂存的逐字段选项随发布带上');
        $this->assertSame(11, $task['payload']['operator_user_id']);
        $this->postJson(self::BASE.'/submissions/1/publish', $body, $this->gw(self::CUSTOMER, 11))->assertStatus(409);

        // 任务日志：本委托的人能看，别人不能
        $this->getJson('/api/v1/partner/sandbox/tasks/'.$r['task_id'], $this->gw(self::CUSTOMER, 12, 'member'))->assertOk()->assertJsonPath('data.kind', 'delegation_publish');
        $this->getJson('/api/v1/partner/sandbox/tasks/'.$r['task_id'], $this->gw(99, 1))->assertStatus(404);
        $this->getJson('/api/v1/partner/sandbox/tasks/99999', $this->gw(self::CUSTOMER, 11))->assertStatus(404);

        $this->up->finish($r['task_id'], 'SUCCEEDED', ['changes' => ['x']]);
        $this->getJson(self::BASE.'/publishes/latest', $this->gw(self::CUSTOMER, 12, 'member'))->assertOk()->assertJsonPath('data.status', 'PUBLISHED')->assertJsonPath('data.can_rollback', true);
        $this->postJson(self::BASE.'/rollback', [], $this->gw(self::CUSTOMER, 12, 'member'))->assertStatus(403);
        $rb = $this->postJson(self::BASE.'/rollback', [], $this->gw(self::CUSTOMER, 11))->assertOk()->json('data');
        $this->assertNotNull($rb['task_id']);
        $this->postJson(self::BASE.'/rollback', [], $this->gw(self::CUSTOMER, 11))->assertStatus(409);
    }

    public function test_switch_off_blocks_publish_but_keeps_reads_and_rollback(): void
    {
        $r = $this->postJson(self::BASE.'/submissions/1/publish', ['hidden_fields_mode' => 'hide', 'gray_release' => false], $this->gw(self::CUSTOMER, 11))->assertOk()->json('data');
        $this->up->finish($r['task_id'], 'SUCCEEDED', []);
        config(['partner.sandbox_enabled' => false]);
        $this->postJson(self::BASE.'/submissions/1/publish', ['hidden_fields_mode' => 'hide', 'gray_release' => false], $this->gw(self::CUSTOMER, 11))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        $this->getJson(self::BASE.'/submissions/1/precheck', $this->gw(self::CUSTOMER, 11))->assertStatus(403)->assertJsonPath('data.feature', 'sandbox');
        $this->getJson(self::BASE.'/status', $this->gw(self::CUSTOMER, 11))->assertOk();
        $this->postJson(self::BASE.'/rollback', [], $this->gw(self::CUSTOMER, 11))->assertOk();
    }

    public function test_admin_requires_platform_and_destroy_needs_two_admins(): void
    {
        $this->getJson('/api/v1/partner/admin/sandbox/sandboxes', $this->gw(self::CUSTOMER, 11))->assertStatus(403);
        $this->getJson('/api/v1/partner/admin/sandbox/sandboxes', $this->admin())->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.state', 'READY');
        $this->getJson('/api/v1/partner/admin/sandbox/sandboxes/7', $this->admin())->assertOk()->assertJsonPath('data.sandbox_company_id', 5000);
        $this->postJson('/api/v1/partner/admin/sandbox/sandboxes/7/destroy', [], $this->admin())->assertStatus(422);
        $rid = $this->postJson('/api/v1/partner/admin/sandbox/sandboxes/7/destroy', ['reason' => '客户要求'], $this->admin(900))->assertOk()->json('data.review.id');
        $this->postJson('/api/v1/partner/admin/sandbox/sandboxes/7/destroy', ['reason' => '再来'], $this->admin(900))->assertStatus(409);
        $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame(0, $this->up->count('company:destroy'));
        $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk();
        $this->assertSame(1, $this->up->count('company:destroy'));
        $this->assertSame('DESTROYED', DB::table('sbx_sandboxes')->where('delegation_id', 7)->value('state'));
    }
}

<?php

namespace Tests\Modules\Sandbox;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Sandbox\Contracts\SandboxGateway;
use App\Modules\Sandbox\Listeners\ExitObligationListener;
use App\Modules\Sandbox\Services\SandboxService;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Mockery;

/** 契约 §7 SandboxGateway：编排顺序、状态机、幂等、失败处理 */
final class SandboxGatewayTest extends SandboxTestCase
{
    private function expectCode(string $code, callable $fn): PartnerException
    {
        try {
            $fn();
        } catch (PartnerException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());

            return $e;
        }
        $this->fail('应当抛 '.$code);
    }

    public function test_gateway_is_bound_to_implementation(): void
    {
        $this->assertInstanceOf(SandboxService::class, app(SandboxGateway::class));
    }

    public function test_switch_off_rejects_build_operations(): void
    {
        config(['partner.sandbox_enabled' => false]);
        $this->delegation();
        $this->expectCode('FEATURE_DISABLED', fn () => $this->svc()->create(7, self::CUSTOMER, [5], false));
        $this->assertSame([], $this->up->calls);
    }

    public function test_create_orders_lock_company_users_billing_clone_and_is_idempotent(): void
    {
        $this->delegation();
        $r = $this->svc()->create(7, self::CUSTOMER, [5, 5, 0], false);
        $this->assertSame([[7, self::CUSTOMER, [5]]], $this->locks, '先上设计锁（基线 = 生产）');
        $this->assertSame(['company:create', 'users:mark', 'billing:alias', 'task:sandbox_clone'], array_column($this->up->calls, 0));
        $this->assertSame([5000, self::CUSTOMER, self::PARTNER, 7], $this->up->calls[2][1], 'AI 点数伙伴出 → 付款方是伙伴企业');
        $this->assertSame(['sandbox_company_id' => 5000, 'task_id' => 100], $r);
        $this->assertSame('CREATING', $this->svc()->status(7)['state']);

        // 重放：不再建企业、不再建任务
        $n = count($this->up->calls);
        $this->assertSame($r, $this->svc()->create(7, self::CUSTOMER, [5], false));
        $this->assertCount($n, $this->up->calls);
        // 别的企业拿同一委托单号
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->create(7, 99, [5], false));
    }

    public function test_clone_failure_then_retry_uses_new_attempt(): void
    {
        $this->delegation();
        $r = $this->svc()->create(7, self::CUSTOMER, [5], false);
        $this->up->finish($r['task_id'], 'FAILED', ['error' => 'SANDBOX_GRANT_FAILED']);
        $st = $this->svc()->status(7);
        $this->assertSame('FAILED', $st['state']);
        $this->assertStringContainsString('SANDBOX_GRANT_FAILED', $st['error']);
        // 失败后 snapshot / publish 都不允许
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->snapshotForReview(7, 1));
        $r2 = $this->svc()->create(7, self::CUSTOMER, [5], false);
        $this->assertNotSame($r['task_id'], $r2['task_id']);
        $this->assertSame(5000, $r2['sandbox_company_id'], '沙箱企业复用，不重建');
        $this->assertSame(1, $this->up->count('company:create'));
        $this->assertSame(['sbx:clone:7:1', 'sbx:clone:7:2'], array_values(array_map(static fn ($c) => $c[1], array_filter($this->up->calls, static fn ($c) => $c[0] === 'task:sandbox_clone'))));
    }

    public function test_lock_conflict_or_company_down_fails_without_cloning(): void
    {
        $this->delegation();
        $this->lockConflicts = [['system_id' => 5, 'delegation_id' => 3]];
        $this->expectCode('DESIGN_LOCK_CONFLICT', fn () => $this->svc()->create(7, self::CUSTOMER, [5], false));
        $this->assertSame(0, $this->up->count('company:create'));
        $this->assertSame('FAILED', $this->svc()->status(7)['state']);

        $this->lockConflicts = [];
        $this->up->companyDown = true;
        $this->expectCode('UPSTREAM_UNAVAILABLE', fn () => $this->svc()->create(7, self::CUSTOMER, [5], false));
        $this->assertSame(0, $this->up->count('task:sandbox_clone'));
    }

    public function test_review_precheck_publish_rollback_state_machine(): void
    {
        $this->delegation();
        $this->submission();
        $this->expectCode('NOT_FOUND', fn () => $this->svc()->rollback(7));
        $this->readySandbox();

        // 提交审核：同步拿差异；重放同一提交不重算
        $snap = $this->svc()->snapshotForReview(7, 1);
        $this->assertSame('DATAFACTORY_REF', $snap['lint'][0]['code']);
        $this->assertSame(2, $snap['summary']['added']);
        $this->assertSame($snap['diff_id'], $this->svc()->snapshotForReview(7, 1)['diff_id']);
        $this->assertSame(1, $this->up->count('task:delegation_snapshot'));

        // 发布前不能回滚
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->rollback(7));

        // 预检：冲突未处理 → 不通过；配额不够 → 不通过
        $this->up->conflicts = [['key' => 'col:9', 'type' => 'column', 'name' => '隐患', 'reason' => '生产被改过']];
        $pc = $this->svc()->precheckPublish(7, 1);
        $this->assertFalse($pc['ok']);
        $this->assertNull($pc['conflicts'][0]['resolution']);
        $this->svc()->stashPublishOptions(7, 1, ['hidden_fields_mode' => 'hide', 'gray_release' => true, 'conflict_resolutions' => ['col:9' => 'skip', 'col:x' => 'bogus']], 11);
        $this->assertTrue($this->svc()->precheckPublish(7, 1)['ok']);
        $this->up->quota['max_cube_systems'] = false;
        $pc = $this->svc()->precheckPublish(7, 1);
        $this->assertFalse($pc['ok']);
        $this->assertSame('max_cube_systems', $pc['quota_issues'][0]['key']);
        $this->up->quota = [];

        // 发布：合并暂存的选项；在途时不能再发布 / 不能销毁
        $p = $this->svc()->actingAs(11)->publish(7, 1, ['hidden_fields_mode' => 'hide', 'gray_release' => true]);
        $task = $this->up->tasks[$p['task_id']];
        $this->assertSame(['col:9' => 'skip'], $task['payload']['options']['conflict_resolutions']);
        $this->assertSame([12], $task['payload']['options']['reviewer_user_ids']);
        $this->assertSame(11, $task['payload']['operator_user_id']);
        $this->assertSame('PUBLISHING', $this->svc()->status(7)['state']);
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->publish(7, 1, []));
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->precheckPublish(7, 1));
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->destroy(7));

        $this->up->finish($p['task_id'], 'SUCCEEDED', ['changes' => ['新建栏目「整改验收」'], 'skipped' => [], 'errors' => [], 'id_map' => ['form:1000000001' => 77, 'col:1000000001' => 77]]);
        $st = $this->svc()->status(7);
        $this->assertSame('PUBLISHED', $st['state']);
        $this->assertSame([77], $st['form_ids']);
        $latest = $this->svc()->latestPublish(7);
        $this->assertTrue($latest['can_rollback']);
        $this->assertSame(['新建栏目「整改验收」'], $latest['report']['changes']);

        // 回滚：只能一次
        $rb = $this->svc()->rollback(7);
        $this->assertSame('ROLLED_BACK', $this->svc()->status(7)['state']);
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->rollback(7));
        $this->assertSame($p['task_id'], $this->up->tasks[$rb['task_id']]['payload']['publish_task_id']);
        $this->up->finish($rb['task_id'], 'COMPENSATE_INCOMPLETE', ['rollback' => ['incomplete' => ['打印模板 3 无法恢复']], 'mismatches' => [['key' => 'print:5/3']]]);
        $latest = $this->svc()->latestPublish(7);
        $this->assertSame('ROLLBACK_INCOMPLETE', $latest['status']);
        $this->assertCount(2, $latest['report']['incomplete']);
        $this->assertFalse($latest['can_rollback']);
    }

    public function test_failed_publish_returns_sandbox_to_ready_with_error(): void
    {
        $this->delegation();
        $this->submission();
        $this->readySandbox();
        $this->svc()->snapshotForReview(7, 1);
        $p = $this->svc()->publish(7, 1, []);
        $this->up->finish($p['task_id'], 'COMPENSATED', ['error' => 'PUBLISH_FAILED', 'rollback' => ['ok' => true, 'incomplete' => []]]);
        $st = $this->svc()->status(7);
        $this->assertSame('READY', $st['state'], 'F 把 PUBLISHING 后的 READY 视为发布失败');
        $this->assertStringContainsString('已自动回到发布前状态', $st['error']);
        $this->assertSame('PUBLISH_FAILED', $this->svc()->latestPublish(7)['status']);
        // 可以重试发布：新的幂等键
        $p2 = $this->svc()->publish(7, 1, []);
        $this->assertNotSame($p['task_id'], $p2['task_id']);
    }

    public function test_pending_snapshot_is_completed_on_read(): void
    {
        $this->delegation();
        $this->submission();
        $this->readySandbox();
        $this->up->snapshotRunsNow = false;
        $snap = $this->svc()->snapshotForReview(7, 1);
        $this->assertTrue($snap['summary']['pending']);
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->publish(7, 1, []));
        $tid = (int) DB::table('sbx_reviews')->value('task_id');
        $this->up->finish($tid, 'SUCCEEDED', ['submission_package' => ['path' => '/p', 'hash' => 'h'], 'summary' => ['added' => 1], 'tree' => [], 'lint' => [], 'quota' => []]);
        $this->assertSame('READY', $this->svc()->review(7, 1)['status']);
    }

    public function test_destroy_cleans_up_everywhere_and_is_idempotent(): void
    {
        $this->delegation();
        $this->readySandbox();
        $this->svc()->destroy(7);
        $this->assertSame(1, $this->up->count('company:destroy'));
        $this->assertSame(1, $this->up->count('users:unmark'));
        $this->assertSame(1, $this->up->count('billing:unalias'));
        $this->assertSame(1, $this->up->count('installer:revoke'), 'K 包：销毁后收回 installer_rw 的沙箱库授权');
        $this->assertSame('DESTROYED', $this->svc()->status(7)['state']);
        $this->assertNotNull(DB::table('dlg_delegations')->where('id', 7)->value('sandbox_destroyed_at'));
        $this->svc()->destroy(7);
        $this->assertSame(1, $this->up->count('company:destroy'));
        $this->expectCode('STATE_CONFLICT', fn () => $this->svc()->create(7, self::CUSTOMER, [5], false));
    }

    public function test_tick_reaps_after_keep_days_only(): void
    {
        $this->delegation(7, ['status' => 'COMPLETED', 'completed_at' => now()->subDays(31)]);
        $this->delegation(8, ['no' => 'WT8', 'status' => 'COMPLETED', 'completed_at' => now()->subDays(5)]);
        $this->readySandbox(7);
        $this->readySandbox(8);
        $r = $this->svc()->tick();
        $this->assertSame(1, $r['destroyed']);
        $this->assertSame('DESTROYED', DB::table('sbx_sandboxes')->where('delegation_id', 7)->value('state'));
        $this->assertSame('READY', DB::table('sbx_sandboxes')->where('delegation_id', 8)->value('state'));
    }

    public function test_exit_requested_registers_in_flight_publish_obligation_and_resolves_on_finish(): void
    {
        $this->delegation();
        $this->submission();
        $this->readySandbox();
        $this->svc()->snapshotForReview(7, 1);
        $p = $this->svc()->publish(7, 1, []);
        $life = Mockery::mock(PartnerLifecycle::class);
        $life->shouldReceive('registerObligation')->once()->with(40, 'SANDBOX', 'sbx:pub:'.$p['publish_id'], 'P5', Mockery::type('string'))->andReturn(1);
        $life->shouldReceive('resolveObligationByRef')->once()->with(40, 'SANDBOX', 'sbx:pub:'.$p['publish_id'], Mockery::type('string'));
        $this->app->instance(PartnerLifecycle::class, $life);
        (new ExitObligationListener())->handle(new PartnerEvent('membership.exit_requested', ['membership_id' => 40], 'u1'));
        (new ExitObligationListener())->handle(new PartnerEvent('membership.exit_requested', ['membership_id' => 41], 'u2'));
        $this->up->finish($p['task_id'], 'SUCCEEDED', []);
        $this->svc()->status(7);
        $this->svc()->status(7);
    }
}

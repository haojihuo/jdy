<?php

namespace Tests\Modules\Sandbox;

use App\Modules\Sandbox\Services\ResidualService;
use Illuminate\Support\Facades\DB;

/**
 * 委托第二批 W1（G §5 ①⑤⑥ + W4 补充）：残留清理队列。
 * 发布自动回滚不完整 / 企业回滚不完整 / 平台放弃后又写进生产的发布 → sbx_residuals；重试 / 标记已处理走双人审核；定时落回结果。
 */
final class W1ResidualTest extends SandboxTestCase
{
    private const ADM = '/api/v1/partner/admin/sandbox/residuals';

    protected function setUp(): void
    {
        parent::setUp();
        $this->delegation();
        $this->submission();
        $this->readySandbox();
        $this->svc()->snapshotForReview(7, 1);
    }

    private function entry(string $op, int $col): array
    {
        return ['op' => $op, 'app' => 5, 'col' => $col, 'def' => 90 + $col, 'old_schema' => null, 'col_is_new' => false];
    }

    private function publishTask(): int
    {
        return (int) $this->svc()->publish(7, 1, ['hidden_fields_mode' => 'hide', 'gray_release' => true])['task_id'];
    }

    public function test_publish_payload_carries_sandbox_company_and_report_marks_gray_audience(): void
    {
        $t = $this->publishTask();
        $this->assertSame(5000, $this->up->tasks[$t]['payload']['sandbox_company_id']);
        $this->up->finish($t, 'SUCCEEDED', ['changes' => ['新建表单「a」（灰度：没找到审核人，只发布给超管）'], 'gray_audience' => 'super_admins']);
        $this->assertSame('super_admins', $this->svc()->latestPublish(7)['report']['gray_audience']);
        $this->assertSame(0, $this->svc()->latestPublish(7)['report']['residuals_open']);
    }

    public function test_compensate_incomplete_goes_to_queue_and_retry_needs_two_admins(): void
    {
        $t = $this->publishTask();
        $this->up->finish($t, 'COMPENSATE_INCOMPLETE', ['error' => 'PUBLISH_FAILED', 'rollback' => [
            'ok' => false, 'incomplete' => ['a', 'b'],
            'incomplete_entries' => [
                ['label' => '表单 #11', 'message' => '撤不掉 1', 'entry' => $this->entry('definition_saved', 11)],
                ['label' => '发布范围 #12', 'message' => '撤不掉 2', 'entry' => $this->entry('form_published', 12)],
            ],
        ]]);
        $pub = $this->svc()->latestPublish(7);
        $this->assertSame('PUBLISH_FAILED', $pub['status']);
        $this->assertSame(2, $pub['report']['residuals_open']);
        // 同步多次不重复收
        $this->svc()->tick();
        $this->assertSame(2, DB::table('sbx_residuals')->count());

        $this->getJson(self::ADM, $this->gw(self::CUSTOMER, 11))->assertStatus(403);
        $items = $this->getJson(self::ADM.'?status=open', $this->admin())->assertOk()->assertJsonPath('data.total', 2)->json('data.items');
        $ids = array_column($items, 'id');
        $this->assertTrue($items[0]['retryable']);
        $this->getJson(self::ADM.'/'.$ids[0], $this->admin())->assertOk()->assertJsonPath('data.entry.op', $items[0]['op']);

        $this->postJson(self::ADM.'/request', ['delegation_id' => 7, 'ids' => $ids, 'action' => 'RETRY'], $this->admin())->assertStatus(422); // 没写原因
        $this->postJson(self::ADM.'/request', ['delegation_id' => 8, 'ids' => $ids, 'action' => 'RETRY', 'reason' => 'x'], $this->admin())->assertStatus(422);
        $rid = $this->postJson(self::ADM.'/request', ['delegation_id' => 7, 'ids' => $ids, 'action' => 'RETRY', 'reason' => '补丁 57 已部署'], $this->admin(900))->assertOk()->json('data.review.id');
        $this->getJson(self::ADM, $this->admin())->assertJsonPath('data.items.0.review_pending', true);
        $this->postJson(self::ADM.'/request', ['delegation_id' => 7, 'ids' => $ids, 'action' => 'DISMISS', 'reason' => 'x'], $this->admin(900))->assertStatus(409); // 同一委托已有待审单
        $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $res = $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk()->json('data');
        $this->assertSame('EXECUTED', $res['status']);

        $task = $this->up->tasks[$res['result']['task_id']];
        $this->assertSame('residual_cleanup', $task['kind']);
        $this->assertSame(self::CUSTOMER, $task['payload']['origin_company_id']);
        $this->assertCount(2, $task['payload']['items']);
        $this->assertSame(2, DB::table('sbx_residuals')->where('status', 'EXECUTING')->count());

        $this->up->finish($task['id'], 'SUCCEEDED', ['results' => [
            ['residual_id' => $ids[0], 'ok' => true, 'message' => '删除发布时另存的表单定义'],
            ['residual_id' => $ids[1], 'ok' => false, 'message' => '接口没部署'],
        ]]);
        $this->assertSame(1, app(ResidualService::class)->tick());
        $this->assertSame('RESOLVED', DB::table('sbx_residuals')->where('id', $ids[0])->value('status'));
        $back = DB::table('sbx_residuals')->where('id', $ids[1])->first();
        $this->assertSame('OPEN', $back->status);
        $this->assertSame('接口没部署', $back->last_error);
        $this->assertSame(1, (int) $back->attempts);
    }

    public function test_rollback_mismatch_is_manual_only_and_can_be_dismissed(): void
    {
        $t = $this->publishTask();
        $this->up->finish($t, 'SUCCEEDED', ['changes' => ['x']]);
        $this->svc()->latestPublish(7);
        $rb = $this->svc()->rollback(7);
        $this->up->finish((int) $rb['task_id'], 'COMPENSATE_INCOMPLETE', ['rollback' => ['ok' => true, 'incomplete' => [], 'incomplete_entries' => []], 'mismatches' => [['key' => 'publish:5']]]);
        $this->assertSame('ROLLBACK_INCOMPLETE', $this->svc()->latestPublish(7)['status']);
        $row = DB::table('sbx_residuals')->first();
        $this->assertSame('rollback', $row->source);
        $this->assertNull($row->entry_json);

        $this->postJson(self::ADM.'/request', ['delegation_id' => 7, 'ids' => [$row->id], 'action' => 'RETRY', 'reason' => 'x'], $this->admin())->assertStatus(422);
        $rid = $this->postJson(self::ADM.'/request', ['delegation_id' => 7, 'ids' => [$row->id], 'action' => 'DISMISS', 'reason' => '已人工核对生产'], $this->admin(900))->assertOk()->json('data.review.id');
        $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        $this->assertSame('DISMISSED', DB::table('sbx_residuals')->where('id', $row->id)->value('status'));
    }

    public function test_abandoned_publish_that_landed_later_can_be_rolled_back_from_queue(): void
    {
        $t = $this->publishTask();
        // W4：平台超时放弃（dlg_publishes 记 ABANDONED），之后安装器任务其实跑成功了
        DB::table('dlg_publishes')->insert(['delegation_id' => 7, 'submission_id' => 1, 'status' => 'ABANDONED', 'published_by' => 11, 'created_at' => now(), 'updated_at' => now()]);
        app(ResidualService::class)->tick();
        $this->assertSame(0, DB::table('sbx_residuals')->count(), '还在跑：先不收');
        $this->up->finish($t, 'SUCCEEDED', ['changes' => ['x']]);
        $this->svc()->tick();
        app(ResidualService::class)->tick();
        app(ResidualService::class)->tick();
        $row = DB::table('sbx_residuals')->first();
        $this->assertSame(1, DB::table('sbx_residuals')->count());
        $this->assertSame('abandoned', $row->source);
        $this->assertSame(ResidualService::OP_ROLLBACK_PUBLISH, $row->op);

        $rid = $this->postJson(self::ADM.'/request', ['delegation_id' => 7, 'ids' => [$row->id], 'action' => 'RETRY', 'reason' => '企业要求撤掉'], $this->admin(900))->assertOk()->json('data.review.id');
        $res = $this->postJson('/api/v1/partner/admin/reviews/'.$rid.'/approve', [], $this->admin(901))->assertOk()->json('data');
        $rbTask = $res['result']['rollback_tasks'][0];
        $this->assertSame('delegation_rollback', $this->up->tasks[$rbTask]['kind']);
        $this->assertSame('ROLLING_BACK', DB::table('sbx_publishes')->value('status'));

        // 回滚仍不完整：撤不掉的另列新条目，这一行算处理完
        $this->up->finish($rbTask, 'COMPENSATE_INCOMPLETE', ['rollback' => ['ok' => false, 'incomplete' => ['x'], 'incomplete_entries' => [['label' => '流程', 'message' => 'm', 'entry' => ['op' => 'flow_enabled', 'app' => 5, 'col' => 3, 'old' => null, 'col_is_new' => false]]]], 'mismatches' => []]);
        $this->svc()->tick();
        app(ResidualService::class)->tick();
        $this->assertSame('RESOLVED', DB::table('sbx_residuals')->where('id', $row->id)->value('status'));
        $this->assertSame(1, DB::table('sbx_residuals')->where('source', 'rollback')->where('op', 'flow_enabled')->where('status', 'OPEN')->count());
    }

    public function test_legacy_harvest_is_idempotent(): void
    {
        $t = $this->publishTask();
        $this->up->finish($t, 'COMPENSATE_INCOMPLETE', ['rollback' => ['ok' => false, 'incomplete' => ['老版 installer 只有文字']]]);
        $this->svc()->latestPublish(7);
        $this->assertSame(1, DB::table('sbx_residuals')->whereNull('entry_json')->count());
        $this->postJson(self::ADM.'/harvest', [], $this->admin())->assertOk();
        $this->postJson(self::ADM.'/harvest', [], $this->admin())->assertOk();
        $this->assertSame(1, DB::table('sbx_residuals')->count(), '已收过的发布不重复收');
        DB::table('sbx_residuals')->delete(); // 模拟第一批留下、从没收过的
        $this->postJson(self::ADM.'/harvest', [], $this->admin())->assertOk()->assertJsonPath('data.created', 1);
        $this->postJson(self::ADM.'/harvest', [], $this->admin())->assertOk()->assertJsonPath('data.created', 0);
        $this->assertSame('legacy', DB::table('sbx_residuals')->value('source'));
    }
}

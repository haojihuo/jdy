<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WalksTheGenerator;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 阶段 8 在 ai-service 这一侧的职责：发放导入令牌、收集进度、定最终状态。
 *
 * 真正的落库在网关进程里跑（见 backend 的 AiImportEngineTest），这里关心的是
 * 「同一会话不会同时跑两次导入」「失败后续传用的是同一条记录」这类状态机问题。
 */
class ImportStageTest extends TestCase
{
    use RefreshDatabase, WalksTheGenerator;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function runs(): ImportRunService
    {
        return $this->app->make(ImportRunService::class);
    }

    /**
     * 同一份蓝图，但会话属于工作台。
     *
     * 只有工作台的会话才有 phase，发布后的状态判定也只在那一支上（向导发布完就结束了，
     * 没有「已发布还能继续改」这回事）。走完七步再改 mode 比另写一遍流程省事得多。
     */
    private function studioAtImport(): AiGenSession
    {
        $session = $this->walkToImport();
        $session->forceFill(['mode' => SessionMode::Studio->value])->save();

        return $session->refresh();
    }

    // ---------- 领取 ----------

    public function test_claiming_a_run_locks_the_session_and_records_the_blueprint_version(): void
    {
        $session = $this->walkToImport();

        $run = $this->runs()->claim($session, 42);

        $this->assertSame(ImportRunStatus::Running, $run->status);
        $this->assertSame(1, $run->attempt);
        $this->assertSame(7, $run->company_id);
        $this->assertNotNull($run->started_at);
        $this->assertSame(
            $this->app->make(BlueprintRepository::class)
                ->latestConfirmed($session, Stage::Precheck)?->id,
            $run->blueprint_id,
        );
        $this->assertSame(SessionStatus::Importing, $session->refresh()->status);
    }

    public function test_a_second_claim_returns_the_run_already_in_flight(): void
    {
        $session = $this->walkToImport();

        $first = $this->runs()->claim($session, 42);
        $second = $this->runs()->claim($session->refresh(), 42);

        // 重复点击不该建出第二条记录，否则两趟导入会各建一个应用
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $second->attempt);
        $this->assertSame(1, AiGenImportRun::query()->count());
    }

    public function test_claiming_after_a_failure_resumes_the_same_run(): void
    {
        $session = $this->walkToImport();

        $run = $this->runs()->claim($session, 42);
        $this->runs()->finish(
            $run,
            ImportRunStatus::Failed,
            idMap: ['app' => ['id' => 88], 'columns' => ['grp_sales' => 200]],
            errors: [['step' => 'columns', 'message' => 'boom']],
            systemAppId: 88,
        );

        $resumed = $this->runs()->claim($session->refresh(), 42);

        // 同一条记录、attempt 加一、已建对象的映射保留下来
        $this->assertSame($run->id, $resumed->id);
        $this->assertSame(2, $resumed->attempt);
        $this->assertSame(88, $resumed->target_system_app_id);
        $this->assertSame(['grp_sales' => 200], $resumed->id_map_json['columns']);
        // 上一次的错误清掉，免得续传成功后还挂着旧报错
        $this->assertNull($resumed->error_json);
        $this->assertSame(ImportRunStatus::Running, $resumed->status);
    }

    public function test_claiming_after_a_rollback_starts_a_new_run(): void
    {
        $session = $this->walkToImport();

        $run = $this->runs()->claim($session, 42);
        $this->runs()->finish($run, ImportRunStatus::RolledBack, idMap: ['app' => ['id' => 88]]);

        // 会话已终止，要重来得先回到导入阶段
        $session->refresh()->update(['status' => SessionStatus::Active->value]);
        $fresh = $this->runs()->claim($session->refresh(), 42);

        // 回滚已经把对象删掉了，续用旧映射会跳过实际上不存在的应用
        $this->assertNotSame($run->id, $fresh->id);
        $this->assertNull($fresh->target_system_app_id);
        $this->assertSame(2, AiGenImportRun::query()->count());
    }

    public function test_a_session_that_has_not_reached_the_import_stage_cannot_claim(): void
    {
        $session = $this->walkToPrecheck();

        $this->expectException(StageConflictException::class);
        $this->runs()->claim($session, 42);
    }

    public function test_a_blueprint_that_failed_precheck_cannot_be_imported(): void
    {
        $session = $this->walkToImport();

        // 模拟用户确认后又把蓝图改坏、重新校验成不通过
        $repository = $this->app->make(BlueprintRepository::class);
        $blueprint = $repository->latest($session)->with('precheck.passed', false);
        $repository->save($session, Stage::Import, $blueprint, 'human', 42);

        $this->expectException(StageConflictException::class);
        $this->runs()->claim($session->refresh(), 42);
    }

    // ---------- 进度 ----------

    public function test_progress_reports_merge_per_object_kind_instead_of_overwriting(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $this->runs()->progress($run, ['done' => 1], ['columns' => ['grp_sales' => 200]], 88);
        $updated = $this->runs()->progress(
            $run->refresh(),
            ['done' => 2],
            ['columns' => ['frm_customer' => 201], 'definitions' => ['frm_customer' => 300]],
        );

        // 网关是分步回报的：整体覆盖会把上一步建好的栏目抹掉
        $this->assertSame(['grp_sales' => 200, 'frm_customer' => 201], $updated->id_map_json['columns']);
        $this->assertSame(['frm_customer' => 300], $updated->id_map_json['definitions']);
        $this->assertSame(2, $updated->progress_json['done']);
        $this->assertSame(88, $updated->target_system_app_id);
    }

    public function test_an_empty_report_leaves_the_record_untouched(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);
        $this->runs()->progress($run, ['done' => 3], ['columns' => ['grp_sales' => 200]]);

        $updated = $this->runs()->progress($run->refresh());

        $this->assertSame(3, $updated->progress_json['done']);
        $this->assertSame(['grp_sales' => 200], $updated->id_map_json['columns']);
    }

    // ---------- 收尾 ----------

    public function test_a_successful_import_completes_the_session(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $finished = $this->runs()->finish(
            $run,
            ImportRunStatus::Succeeded,
            progress: ['total' => 8, 'done' => 8],
            idMap: ['app' => ['id' => 88]],
            systemAppId: 88,
        );

        $this->assertSame(ImportRunStatus::Succeeded, $finished->status);
        $this->assertNotNull($finished->finished_at);
        $this->assertSame(Stage::Done, $session->refresh()->stage);
        $this->assertSame(SessionStatus::Completed, $session->refresh()->status);
    }

    public function test_a_partial_import_stays_on_the_import_stage_so_it_can_be_resumed(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $finished = $this->runs()->finish(
            $run,
            ImportRunStatus::PartiallySucceeded,
            errors: [['step' => 'prints', 'message' => '打印服务不可用']],
        );

        // 主体可用但有挂件没建上，停在导入阶段让用户决定续传还是就这样
        $this->assertTrue($finished->status->canResume());
        $this->assertSame(Stage::Import, $session->refresh()->stage);
        $this->assertSame(SessionStatus::Failed, $session->refresh()->status);
        $this->assertSame('prints', $finished->error_json[0]['step']);
    }

    /**
     * 额度截断和「真的建不出来」得分开看。
     *
     * 网关把额度连带的失败也标成同一个业务码，所以这一侧的判据是「失败全都出自额度」。
     * 这种系统栏目、表单、审批流、打印模板一个不少，只差几张报表 —— 判成发布失败的话，
     * 用户既进不去也改不了，而他能做的只有升级套餐。
     */
    public function test_a_publish_stopped_only_by_the_plan_quota_still_counts_as_published(): void
    {
        $session = $this->studioAtImport();
        $run = $this->runs()->claim($session, 42);

        $finished = $this->runs()->finish(
            $run,
            ImportRunStatus::PartiallySucceeded,
            progress: ['total' => 20, 'done' => 14, 'steps' => [
                ['key' => 'columns', 'total' => 4, 'done' => 4],
                ['key' => 'data_flows', 'total' => 8, 'done' => 2],
                ['key' => 'pages', 'total' => 8, 'done' => 4],
            ]],
            errors: [
                ['step' => 'data_flows', 'message' => '额度已用完', 'remote_code' => AiGenImportRun::QUOTA_EXCEEDED],
                ['step' => 'pages', 'message' => '报表页在等它的报表', 'remote_code' => AiGenImportRun::QUOTA_EXCEEDED],
            ],
            systemAppId: 88,
        );

        $session->refresh();

        $this->assertTrue($finished->blockedOnlyByQuota());
        $this->assertSame(SessionPhase::Published, $session->phaseOrDerived());
        $this->assertSame(SessionStatus::Active, $session->status);
        $this->assertSame(88, $session->target_system_app_id);
        // 阶段留在 import：升级套餐之后还要按同一条记录续传，把缺的报表补上
        $this->assertSame(Stage::Import, $session->stage);
        $this->assertTrue($finished->status->canResume());

        $gap = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$session->id}")
            ->assertOk()
            ->json('data.publish_gap');

        $this->assertSame('data_factory_quota', $gap['reason']);
        $this->assertSame(6, $gap['missing_reports']);
        $this->assertSame(4, $gap['missing_pages']);
        $this->assertStringContainsString('还差 6 张报表和 4 个报表页', $gap['message']);
    }

    public function test_one_real_failure_among_them_is_still_a_failed_publish(): void
    {
        $session = $this->studioAtImport();
        $run = $this->runs()->claim($session, 42);

        $finished = $this->runs()->finish(
            $run,
            ImportRunStatus::PartiallySucceeded,
            errors: [
                ['step' => 'data_flows', 'message' => '额度已用完', 'remote_code' => AiGenImportRun::QUOTA_EXCEEDED],
                ['step' => 'prints', 'message' => '打印服务不可用', 'remote_code' => null],
            ],
            systemAppId: 88,
        );

        $this->assertFalse($finished->blockedOnlyByQuota());
        $this->assertSame(SessionPhase::Ready, $session->refresh()->phaseOrDerived());
        $this->assertSame(SessionStatus::Failed, $session->refresh()->status);

        // H2：以前这里是 null —— 界面没提示也没入口。现在给出「继续发布」的缺口，但不冒充已发布
        $gap = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$session->id}")
            ->json('data.publish_gap');
        $this->assertSame('needs_fix', $gap['kind']);
        $this->assertTrue($gap['resumable']);
        $this->assertSame(88, $gap['app_id']);
        $this->assertStringContainsString('继续发布', $gap['message']);
        $this->assertStringContainsString('打印服务不可用', $gap['message']);
    }

    public function test_downstream_outage_partial_publish_is_retryable_and_says_what_is_missing(): void
    {
        $session = $this->studioAtImport();
        $run = $this->runs()->claim($session, 42);

        // 会话 119 那一趟的形状：数据工厂 500 / 502（remote_code 为空），报表页跟着没建成
        $finished = $this->runs()->finish(
            $run,
            ImportRunStatus::PartiallySucceeded,
            progress: ['total' => 30, 'done' => 25, 'steps' => [
                ['key' => 'app', 'total' => 1, 'done' => 1],
                ['key' => 'columns', 'total' => 4, 'done' => 4],
                ['key' => 'definitions', 'total' => 3, 'done' => 3],
                ['key' => 'data_flows', 'total' => 10, 'done' => 7],
                ['key' => 'pages', 'total' => 12, 'done' => 10],
            ]],
            idMap: ['app' => ['id' => 88], 'columns' => ['grp_a' => 1]],
            errors: [
                ['step' => 'data_flows', 'object_key' => 'infer_a', 'message' => 'Server Error', 'http_status' => 500, 'remote_code' => null],
                ['step' => 'data_flows', 'object_key' => 'infer_b', 'message' => "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'company_id'", 'http_status' => 502, 'remote_code' => null],
                ['step' => 'data_flows', 'object_key' => 'infer_c', 'message' => 'cURL error 7: Failed to connect', 'http_status' => 0, 'remote_code' => null],
                ['step' => 'pages', 'object_key' => 'frm_view_infer_b', 'message' => '报表页「按月统计」对应的报表没有建成，页面里暂时没有数据。', 'http_status' => 0, 'remote_code' => null],
            ],
            systemAppId: 88,
        );

        $this->assertTrue($finished->blockedOnlyRetryably());
        $this->assertFalse($finished->blockedOnlySoftly());
        // 会话阶段的走法不变：仍停在 import / ready，等续传
        $session->refresh();
        $this->assertSame(SessionPhase::Ready, $session->phaseOrDerived());
        $this->assertSame(Stage::Import, $session->stage);

        $gap = $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$session->id}")
            ->assertOk()
            ->json('data.publish_gap');

        $this->assertSame('downstream_unavailable', $gap['reason']);
        $this->assertSame('retryable', $gap['kind']);
        $this->assertSame(3, $gap['missing_reports']);
        $this->assertSame(2, $gap['missing_pages']);
        $this->assertSame(88, $gap['app_id']);
        $this->assertStringContainsString('数据工厂服务', $gap['message']);
        $this->assertStringContainsString('不会重复建', $gap['message']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($gap, JSON_UNESCAPED_UNICODE));
        $this->assertContains('4 个栏目', $gap['built']);
        $this->assertSame(['retryable', 'retryable', 'retryable', 'dependent'], array_column($gap['items'], 'kind'));
        $this->assertSame('按月统计', $gap['items'][3]['name']);
    }

    public function test_continue_publishing_reuses_the_same_run_app_and_id_map(): void
    {
        $session = $this->studioAtImport();
        $run = $this->runs()->claim($session, 42);
        $this->runs()->finish(
            $run,
            ImportRunStatus::PartiallySucceeded,
            idMap: ['app' => ['id' => 88], 'definitions' => ['frm_contract' => 5]],
            errors: [['step' => 'data_flows', 'object_key' => 'x', 'message' => 'Bad Gateway', 'http_status' => 502, 'remote_code' => null]],
            systemAppId: 88,
        );

        $again = $this->runs()->claim($session->refresh(), 42);

        // 同一条记录续传：已建的应用和表单都在地址簿里，导入器会跳过，不会建第二套
        $this->assertSame($run->id, $again->id);
        $this->assertSame(2, $again->attempt);
        $this->assertSame(88, $again->target_system_app_id);
        $this->assertSame(5, $again->id_map_json['definitions']['frm_contract']);
    }

    public function test_a_rollback_marks_the_session_abandoned(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $finished = $this->runs()->finish($run, ImportRunStatus::RolledBack);

        $this->assertSame(ImportRunStatus::RolledBack, $finished->status);
        $this->assertFalse($finished->status->canResume());
        $this->assertSame(SessionStatus::Abandoned, $session->refresh()->status);
    }

    // ---------- HTTP ----------

    public function test_the_claim_endpoint_hands_the_gateway_the_whole_blueprint(): void
    {
        $session = $this->walkToImport();

        $response = $this->postJson('/api/v1/ai/sessions/'.$session->id.'/import-runs', [], $this->headers());

        $response->assertOk()
            ->assertJsonPath('data.run.status', 'running')
            ->assertJsonPath('data.session.stage', 'import')
            ->assertJsonPath('data.blueprint.app.name', 'Sales CRM');

        // 网关要靠这三段落库：栏目树、表单文档、产物
        $blueprint = $response->json('data.blueprint');
        $this->assertCount(4, $blueprint['columns']);
        $this->assertArrayHasKey('frm_contract', $blueprint['forms']);
        $this->assertCount(1, $blueprint['approval_flows']);
        $this->assertCount(2, $blueprint['print_templates']);
        $this->assertTrue($blueprint['precheck']['passed']);
    }

    public function test_the_progress_endpoint_computes_the_percentage_server_side(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $this->patchJson('/api/v1/ai/sessions/'.$session->id.'/import-runs/'.$run->id, [
            'progress' => ['total' => 8, 'done' => 2, 'step' => 'columns'],
            'id_map' => ['columns' => ['grp_sales' => 200]],
            'system_app_id' => 88,
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.percent', 25)
            ->assertJsonPath('data.current_step', 'columns')
            ->assertJsonPath('data.system_app_id', 88);
    }

    public function test_the_latest_endpoint_returns_null_before_any_import(): void
    {
        $session = $this->walkToImport();

        $this->getJson('/api/v1/ai/sessions/'.$session->id.'/import-runs/latest', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.run', null)
            ->assertJsonPath('data.session.stage', 'import');
    }

    public function test_the_finish_endpoint_rejects_a_status_outside_the_vocabulary(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $this->postJson('/api/v1/ai/sessions/'.$session->id.'/import-runs/'.$run->id.'/finish', [
            'status' => 'mostly_fine',
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_a_run_from_another_session_is_not_found(): void
    {
        $session = $this->walkToImport();
        $run = $this->runs()->claim($session, 42);

        $other = AiGenSession::query()->create([
            'company_id' => 7,
            'user_id' => 42,
            'stage' => Stage::Import->value,
            'status' => SessionStatus::Active->value,
            'title' => '另一个会话',
            'intent_text' => '另一个需求',
        ]);

        $this->patchJson('/api/v1/ai/sessions/'.$other->id.'/import-runs/'.$run->id, [
            'progress' => ['done' => 99],
        ], $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('code', 'IMPORT_RUN_NOT_FOUND');
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }
}

<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\ImportRunStatus;
use App\Domain\Generation\Stage;
use App\Jobs\ImportBlueprintJob;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use App\Models\AiGenSyncStep;
use App\Publish\BlueprintImporter;
use App\Publish\BlueprintSyncer;
use App\Publish\Sync\SyncIncompleteException;
use App\Publish\Sync\SyncSteps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 契约 43 第 7 节 · C 块：同步到在用系统「要么全改，要么不改」（T-C1 ~ T-C10）。
 *
 * 平台全部用 Http::fake 打桩（TenantWriter 走的就是这些地址），按「第几次调用某个地址」注入失败；
 * 运行记录、同步日志走真库（sqlite 内存库）。任务的收尾回报（AiRunClient → ai-service 自己）在桩里
 * 直接转给 ImportRunService::finishSync，等于走了一遍真实收尾。
 */
class AtomicSyncTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 1;

    private const USER = 5;

    private const APP = 100;

    /** @var array<int, array{method: string, url: string, body: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, int> 「方法 地址」出现过几次 */
    private array $seen = [];

    /** @var array<string, array<int, int>> 「方法 地址片段」=> 第几次调用时失败（从 1 数） */
    private array $failAt = [];

    private int $nextId = 700;

    private ?AiGenSession $session = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'tenant.enabled' => false,
            'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub',
            'atomic.self_url' => 'http://ai.stub',
            'atomic.internal_token' => 'test-internal-token',
            'atomic.company_url' => 'http://company.stub',
            'atomic.forms_url' => 'http://forms.stub',
            'atomic.print_url' => 'http://print.stub',
            'atomic.workflow_url' => 'http://workflow.stub',
            'atomic.data_factory_url' => 'http://datafactory.stub',
            'atomic.data_factory_app_id' => 1,
            'ai_models.plan.atomic_sync' => true,
            'ai_models.plan.atomic_sync_delete_rollback' => true,
        ]);

        $this->fakePlatform();
    }

    // ---------------- T-C1 顺序 ----------------

    public function test_c1_steps_run_create_then_update_then_delete_and_users_are_deleted_before_what_they_use(): void
    {
        $plan = SyncSteps::plan($this->current(), $this->published(), $this->idMap());
        $order = array_map(static fn (array $s): string => $s['phase'].':'.$s['kind'].':'.$s['action'].':'.$s['object_key'], $plan['steps']);

        $this->assertSame([
            'create:column:create:frm_pay',
            'create:definition:save_version:frm_pay',
            'create:print:create:frm_pay',
            'update:app:rename:app',
            'update:column:rename:frm_contract',
            'update:definition:save_version:frm_contract',
            'update:flow:enable:frm_contract',
            'update:print:update:frm_contract',
            'update:data_flow:replace:contract_amount_by_month',
            'delete:data_flow:delete:old_report',
            'delete:print:delete:frm_old',
            'delete:column:delete:frm_old',
            'delete:column:delete:grp_old',
        ], $order);

        $finish = $this->runSync();

        $this->assertSame('succeeded', $finish['status']);
        $this->assertSame('atomic', $finish['sync_mode']);

        // 平台上真实的写调用也是这个顺序：新栏目最先、删分组最后；删报表在删它所在的单据之前
        $writes = $this->writes();
        $this->assertSame('POST http://company.stub/api/v1/system-apps/100/columns', $writes[0]);
        $this->assertSame('DELETE http://company.stub/api/v1/system-apps/100/columns/205', end($writes));
        $this->assertLessThan(
            array_search('DELETE http://company.stub/api/v1/system-apps/100/columns/204', $writes, true),
            array_search('DELETE http://datafactory.stub/api/v1/flows/601', $writes, true),
        );

        // 新单据的选择数据指向本趟刚建的栏目（建好后回填）
        $payDef = $this->bodiesFor('POST', 'http://forms.stub/api/v1/forms/designer/definitions')[0];
        $this->assertSame(202, $payDef['schema']['fieldSchema'][0]['specialSettings']['sourceColumnId']);

        $session = $this->session->refresh();
        $this->assertSame($this->currentId(), (int) $session->published_blueprint_id, '全部成功才推基准');

        $run = $this->lastRun();
        $this->assertSame(ImportRunStatus::Succeeded, $run->status);
        $this->assertArrayNotHasKey('frm_old', $run->id_map_json['columns'], '删掉的栏目从地址簿里去掉（整份替换，不再合并回来）');
        $this->assertSame(204, $run->id_map_json[SyncSteps::TRASHED]['frm_old']);
        $this->assertSame(['done' => 13, 'failed' => 0, 'compensated' => 0], $this->steps());
    }

    // ---------------- T-C2 预检 ----------------

    /** @return array<string, array{0: string}> */
    public static function precheckCases(): array
    {
        return ['缺地址簿' => ['missing_id'], '悬空引用' => ['dangling'], '定义拼不出' => ['broken_form'], '报表字段不在' => ['missing_field'], '平台不通' => ['platform_down']];
    }

    /** @dataProvider precheckCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('precheckCases')]
    public function test_c2_precheck_failures_write_nothing(string $case): void
    {
        $current = $this->current();
        $idMap = $this->idMap();

        match ($case) {
            'missing_id' => (function () use (&$idMap): void {
                unset($idMap['columns']['frm_contract']);
            })(),
            'dangling' => $current['forms']['frm_pay']['fieldSchema'][0]['specialSettings']['__targetFormKey'] = 'frm_ghost',
            'broken_form' => $current['forms']['frm_contract']['fieldSchema'] = 'broken',
            'missing_field' => $current['data_flows'][0]['data']['nodes'][0]['config']['select_field_codes'] = ['no_such_field'],
            'platform_down' => $this->failAt['GET http://company.stub/api/v1/system-apps/100'] = [1],
        };

        $finish = $this->runSync($current, $idMap);

        $this->assertSame('failed', $finish['status']);
        $this->assertSame('SYNC_PRECHECK_FAILED', $finish['errors'][0]['code']);
        $this->assertSame([], $this->writes(), '平台一处没动');
        $this->assertSame($this->publishedId(), (int) $this->session->refresh()->published_blueprint_id);
        $this->assertSame(0, AiGenSyncStep::query()->count());
        $this->assertSame(ImportRunStatus::Failed, $this->lastRun()->status);
        $this->assertEquals($idMap, $this->lastRun()->id_map_json, '地址簿不变');
    }

    // ---------------- T-C3 create 段失败 ----------------

    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function createFailures(): array
    {
        return [
            '首' => ['POST http://company.stub/api/v1/system-apps/100/columns', []],
            '中' => ['POST http://forms.stub/api/v1/forms/designer/definitions', ['DELETE http://company.stub/api/v1/system-apps/100/columns/700']],
            '末' => ['POST http://print.stub/api/v1/print-templates', ['DELETE http://company.stub/api/v1/system-apps/100/columns/700']],
        ];
    }

    /**
     * @dataProvider createFailures
     *
     * @param  array<int, string>  $undo
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('createFailures')]
    public function test_c3_a_failure_anywhere_in_the_create_phase_undoes_everything_done_so_far(string $target, array $undo): void
    {
        $this->failAt[$target] = [1];

        $finish = $this->runSync();

        $this->assertSame('rolled_back', $finish['status']);
        $this->assertSame('SYNC_ROLLED_BACK', $finish['errors'][0]['code']);
        $this->assertStringContainsString('正在用的系统已经退回同步前的样子', $finish['errors'][0]['message']);

        $writes = $this->writes();
        $after = array_slice($writes, (int) array_search($target, $writes, true) + 1);
        $this->assertSame($undo, $after, '只撤做过的，别的不碰');
        $this->assertNotContains('PUT http://company.stub/api/v1/system-apps/100', $writes, 'update 段没开始');

        $run = $this->lastRun();
        $this->assertSame(ImportRunStatus::RolledBack, $run->status);
        $before = $this->idMap();
        foreach (['columns', 'definitions', 'prints', 'flows', 'data_flows'] as $kind) {
            $this->assertEquals($before[$kind], $run->id_map_json[$kind] ?? null, '地址簿 '.$kind.' 还原');
        }
        $this->assertSame($this->publishedId(), (int) $this->session->refresh()->published_blueprint_id);
    }

    // ---------------- T-C4 update 段失败 ----------------

    public function test_c4_an_update_failure_switches_everything_back(): void
    {
        // 最后一个 update 步骤（报表整图替换）存成功了、发布失败：写到一半，也要换回旧图
        $this->failAt['POST http://datafactory.stub/api/v1/flows/600/publish'] = [1];

        $finish = $this->runSync();

        $this->assertSame('rolled_back', $finish['status']);
        $failedAt = array_search('POST http://datafactory.stub/api/v1/flows/600/publish', $this->writeSequence(), true);
        $undo = array_slice($this->calls, $failedAt + 1);
        $undoCalls = array_map(static fn (array $c): string => $c['method'].' '.$c['url'], $undo);

        // 报表：用旧图（只取 contract_no）再替换并发布
        $saves = array_values(array_filter($undo, static fn (array $c): bool => str_ends_with($c['url'], '/flows/save')));
        $this->assertSame(600, $saves[0]['body']['flow_id']);
        $this->assertSame(['contract_no'], $saves[0]['body']['nodes'][0]['config']['select_field_codes']);
        $this->assertContains('POST http://datafactory.stub/api/v1/flows/600/publish', $undoCalls);

        // 打印：旧名字、旧内容原地改回
        $print = $this->bodyOf($undo, 'PUT', 'http://print.stub/api/v1/print-templates/401');
        $this->assertSame('合同打印', $print['name']);
        $this->assertSame(['v' => 1], $print['data']);

        // 审批流：重新启用旧版本 501
        $this->assertContains('POST http://workflow.stub/api/v1/approval-flows/501/enable', $undoCalls);

        // 表单：用上次落库的旧定义再存一版
        $def = $this->bodyOf($undo, 'POST', 'http://forms.stub/api/v1/forms/designer/definitions');
        $this->assertSame(202, $def['column_id']);
        $this->assertSame(['contract_no', 'amount'], array_column($def['schema']['fieldSchema'], 'code'));

        // 改名改回去、系统名改回去、新栏目删掉
        $this->assertSame('合同', $this->bodyOf($undo, 'PUT', 'http://company.stub/api/v1/system-apps/100/columns/202/name')['name']);
        $this->assertSame('合同管理', $this->bodyOf($undo, 'PUT', 'http://company.stub/api/v1/system-apps/100')['name']);
        $this->assertContains('DELETE http://company.stub/api/v1/system-apps/100/columns/700', $undoCalls);

        // 新建的付款打印模板删掉
        $this->assertTrue(collect($undoCalls)->contains(fn (string $c): bool => str_starts_with($c, 'DELETE http://print.stub/api/v1/print-templates/')));

        // 删除段一步都没走
        $this->assertNotContains('DELETE http://company.stub/api/v1/system-apps/100/columns/204', $this->writeSequence());

        $run = $this->lastRun();
        $this->assertSame(['id' => 501, 'enabled' => true], $run->id_map_json['flows']['frm_contract']);
        $this->assertSame(401, $run->id_map_json['prints']['合同打印']);
        $this->assertSame('rollback', $run->phase_reached);
    }

    // ---------------- T-C5 退回又失败 → 重试 ----------------

    public function test_c5_c7_c8_rollback_failure_leaves_incomplete_locks_the_blueprint_and_retry_finishes_the_rollback_once(): void
    {
        $this->failAt['POST http://datafactory.stub/api/v1/flows/600/publish'] = [1];
        // 退回时启用旧审批流失败、新建一版兜底也失败
        $this->failAt['POST http://workflow.stub/api/v1/approval-flows/501/enable'] = [1];
        $this->failAt['POST http://workflow.stub/api/v1/approval-flows/versions'] = [2];

        $finish = $this->runSync();

        $this->assertSame('incomplete', $finish['status']);
        $this->assertSame('rollback', $finish['phase_reached']);
        $this->assertSame('SYNC_INCOMPLETE', $finish['errors'][0]['code']);

        $run = $this->lastRun();
        $this->assertSame(ImportRunStatus::Incomplete, $run->status);
        $this->assertTrue($run->status->canResume());

        // T-C8：同步没完成期间，任何蓝图写入都被拒
        try {
            app(BlueprintRepository::class)->save($this->session->refresh(), Stage::Done, Blueprint::fromArray($this->current()), 'human', self::USER);
            $this->fail('同步没完成时不该还能存蓝图');
        } catch (SyncIncompleteException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('SYNC_INCOMPLETE', $e->render(\Illuminate\Http\Request::create('/api/v1/ai/sessions/1/chat', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']))->getData(true)['code']);
        }
        $this->assertSame(2, AiGenBlueprint::query()->where('session_id', $this->session->id)->count());

        // 7.5：顶栏状态
        $latest = $this->getJson('/api/v1/ai/sessions/'.$this->session->id.'/import-runs/latest?kind=sync', $this->internalHeaders())->assertOk()->json('data.run');
        $this->assertSame('incomplete', $latest['sync_state']);
        $this->assertSame('rollback', $latest['incomplete_phase']);
        $this->assertGreaterThan(0, $latest['steps_summary']['compensated']);

        $deletesBefore = $this->callCount('DELETE http://company.stub/api/v1/system-apps/100/columns/700');
        $this->assertSame(0, $deletesBefore, '停在审批流那一步，新栏目还没轮到删');
        $printRestores = $this->callCount('PUT http://print.stub/api/v1/print-templates/401');

        // 重试：同一条记录续跑（不开新记录），接着退回
        $this->failAt = [];
        $claim = $this->claim();
        $this->assertSame($run->id, $claim['run']['id']);
        $this->assertTrue($claim['sync']['resume']);
        $this->assertSame(1, AiGenImportRun::query()->where('kind', 'sync')->count());

        $finish = $this->runJob($claim);

        $this->assertSame('rolled_back', $finish['status']);
        $this->assertSame(1, $this->callCount('DELETE http://company.stub/api/v1/system-apps/100/columns/700'));
        $this->assertSame($printRestores, $this->callCount('PUT http://print.stub/api/v1/print-templates/401'), 'T-C7：已退回的步骤不再做第二次');
        $this->assertSame(2, $this->callCount('POST http://workflow.stub/api/v1/approval-flows/501/enable'));

        // 锁解开了
        app(BlueprintRepository::class)->save($this->session->refresh(), Stage::Done, Blueprint::fromArray($this->current()), 'human', self::USER);
        $this->assertSame($this->publishedId(), (int) $this->session->refresh()->published_blueprint_id);
    }

    // ---------------- T-C6 删除段失败（删除不纳入退回时） ----------------

    public function test_c6_c7_a_delete_failure_without_delete_rollback_is_incomplete_and_retry_only_finishes_the_rest(): void
    {
        config(['ai_models.plan.atomic_sync_delete_rollback' => false]);
        $this->failAt['DELETE http://company.stub/api/v1/system-apps/100/columns/204'] = [1];

        $finish = $this->runSync();

        $this->assertSame('incomplete', $finish['status']);
        $this->assertSame('delete', $finish['phase_reached']);
        $this->assertSame($this->publishedId(), (int) $this->session->refresh()->published_blueprint_id);
        $this->assertSame(1, $this->callCount('DELETE http://datafactory.stub/api/v1/flows/601'));
        $this->assertSame(0, $this->callCount('DELETE http://company.stub/api/v1/system-apps/100/columns/205'));

        $latest = $this->getJson('/api/v1/ai/sessions/'.$this->session->id.'/import-runs/latest?kind=sync', $this->internalHeaders())->json('data.run');
        $this->assertSame('delete', $latest['incomplete_phase']);

        $writesBefore = count($this->writes());
        $claim = $this->claim();
        $this->assertTrue($claim['sync']['resume']);
        $finish = $this->runJob($claim);

        $this->assertSame('succeeded', $finish['status']);
        $this->assertSame([
            'DELETE http://company.stub/api/v1/system-apps/100/columns/204',
            'DELETE http://company.stub/api/v1/system-apps/100/columns/205',
        ], array_slice($this->writes(), $writesBefore), '重试只把剩下的删完');
        $this->assertSame(1, $this->callCount('DELETE http://datafactory.stub/api/v1/flows/601'), 'T-C7：删过的报表不再删第二次');
        $this->assertSame($this->currentId(), (int) $this->session->refresh()->published_blueprint_id, '续删完才推基准');
        $this->assertContains('删除栏目「旧单」', $finish['changes']);
    }

    /** 删除段失败、删除纳入退回（开发服实测可恢复）：删掉的栏目恢复、删掉的报表和打印模板按旧内容重建 */
    public function test_c6_a_delete_failure_with_delete_rollback_restores_what_was_deleted(): void
    {
        $this->failAt['DELETE http://company.stub/api/v1/system-apps/100/columns/205'] = [1];

        $finish = $this->runSync();

        $this->assertSame('rolled_back', $finish['status']);
        $writes = $this->writeSequence();
        $this->assertContains('POST http://company.stub/api/v1/system-apps/100/columns/204/restore', $writes);

        $recreated = array_values(array_filter($this->calls, static fn (array $c): bool => str_ends_with($c['url'], '/flows/save') && ! isset($c['body']['flow_id'])));
        $this->assertSame('旧报表', $recreated[0]['body']['flow_name']);
        $this->assertSame('旧单打印', $this->bodiesFor('POST', 'http://print.stub/api/v1/print-templates')[1]['name']);

        $run = $this->lastRun();
        $this->assertSame(204, $run->id_map_json['columns']['frm_old']);
        $this->assertArrayNotHasKey('frm_old', $run->id_map_json[SyncSteps::TRASHED] ?? []);
        $this->assertNotSame(601, $run->id_map_json['data_flows']['old_report']['id'], '重建的报表是新 id，地址簿跟着换');

        // 下一趟同步的地址簿取的就是这一趟退回后的（含重建出来的新 id）
        $this->assertSame($run->id_map_json['data_flows'], app(ImportRunService::class)->latestIdMap($this->session->refresh())['data_flows']);
    }

    // ---------------- T-C9 开关关掉 = 老逻辑 ----------------

    public function test_c9_switch_off_keeps_the_old_best_effort_sync(): void
    {
        config(['ai_models.plan.atomic_sync' => false]);
        $this->failAt['POST http://datafactory.stub/api/v1/flows/600/publish'] = [1];

        $claim = $this->claim();
        $this->assertArrayNotHasKey('sync', $claim);
        $this->assertNull($this->lastRun()->getAttribute('sync_mode'));

        $finish = $this->runJob($claim);

        $this->assertSame('partially_succeeded', $finish['status']);
        $this->assertArrayNotHasKey('sync_mode', $finish);
        $this->assertSame(0, AiGenSyncStep::query()->count());
        // 老逻辑：先删栏目、失败了也不退
        $this->assertNotContains('GET http://company.stub/api/v1/system-apps/100', $this->writeSequence(), '老逻辑没有预检探活');
        $this->assertContains('DELETE http://company.stub/api/v1/system-apps/100/columns/204', $this->writeSequence());

        // 老运行记录不许报原子同步才有的状态
        $this->postJson('/api/v1/ai/sessions/'.$this->session->id.'/sync-runs/'.$claim['run']['id'].'/finish', ['status' => 'rolled_back'], $this->internalHeaders())
            ->assertStatus(422)->assertJsonPath('code', 'SYNC_STATUS_INVALID');
    }

    // ---------------- T-C10 任务崩溃 ----------------

    public function test_c10_a_crashed_job_rolls_back_before_reporting(): void
    {
        $claim = $this->claim();
        $runId = (int) $claim['run']['id'];

        // 模拟任务做完 create 段就崩了：日志里有做过的步骤，然后 failed() 被调
        $this->failAt['PUT http://company.stub/api/v1/system-apps/100'] = [1];
        app(BlueprintSyncer::class)->syncAtomic(
            new \App\Publish\TenantWriter(self::COMPANY, self::USER),
            new \App\Publish\Sync\SyncPlatform(self::COMPANY, self::USER),
            new \App\Publish\Sync\SyncJournal(self::COMPANY, (int) $this->session->id, $runId),
            self::APP,
            $this->current(),
            $this->published(),
            $this->idMap(),
        );
        // 把日志改回「崩在半路」的样子：退回行删掉、做过的步骤恢复成 done
        AiGenSyncStep::query()->where('phase', 'rollback')->delete();
        AiGenSyncStep::query()->where('status', 'compensated')->update(['status' => 'done']);
        AiGenSyncStep::query()->where('status', 'failed')->delete();
        AiGenImportRun::query()->whereKey($runId)->update(['phase_reached' => 'update', 'status' => 'running']);
        $this->calls = [];
        $this->failAt = [];

        (new ImportBlueprintJob((int) $this->session->id, self::COMPANY, self::USER, 'sync', $claim))->failed(new \RuntimeException('Job timed out'));

        $finish = $this->lastFinish();
        $this->assertSame('rolled_back', $finish['status']);
        $this->assertContains('DELETE http://company.stub/api/v1/system-apps/100/columns/700', $this->writeSequence());
        $this->assertStringContainsString('后台同步任务异常退出', $finish['errors'][1]['message']);
    }

    // ---------------- 其它：已有一趟在跑、续跑文案 ----------------

    public function test_a_second_click_while_a_run_is_going_does_not_start_another_job(): void
    {
        $first = $this->claim();
        $second = $this->claim();

        $this->assertSame($first['run']['id'], $second['run']['id']);
        $this->assertTrue($second['sync']['already_running']);
        $this->assertFalse($first['sync']['already_running']);
    }

    public function test_publish_controller_says_it_is_resuming_and_does_not_dispatch_when_already_running(): void
    {
        Queue::fake();
        $this->claimOverride = ['sync' => ['mode' => 'atomic', 'resume' => true, 'already_running' => false, 'phase_reached' => 'rollback']];

        $res = $this->postJson('/api/v1/ai/sessions/7/sync', [], ['X-Company-Id' => '1', 'X-User-Id' => '5'])->assertStatus(202);
        $this->assertStringContainsString('退回同步前', $res->json('data.message'));
        $this->assertTrue($res->json('data.run.resumed'));
        Queue::assertPushed(ImportBlueprintJob::class, 1);

        $this->claimOverride = ['sync' => ['mode' => 'atomic', 'resume' => false, 'already_running' => true, 'phase_reached' => null]];
        $res = $this->postJson('/api/v1/ai/sessions/7/sync', [], ['X-Company-Id' => '1', 'X-User-Id' => '5'])->assertStatus(202);
        $this->assertStringContainsString('还在进行中', $res->json('data.message'));
        Queue::assertPushed(ImportBlueprintJob::class, 1);
    }

    // ======================= 脚手架 =======================

    /** @var array<string, mixed>|null 给 PublishController 用例：ai.stub 的 sync-runs 直接回这份 */
    private ?array $claimOverride = null;

    /**
     * 领一趟 + 跑任务，返回收尾时报给 ai-service 的内容。
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>|null  $idMap
     * @return array<string, mixed>
     */
    private function runSync(?array $current = null, ?array $idMap = null): array
    {
        $this->seedSession($current ?? $this->current(), $idMap ?? $this->idMap());

        return $this->runJob($this->claim());
    }

    /**
     * @param  array<string, mixed>  $claim
     * @return array<string, mixed>
     */
    private function runJob(array $claim): array
    {
        $job = new ImportBlueprintJob((int) $this->session->id, self::COMPANY, self::USER, 'sync', $claim);
        $job->handle(app(BlueprintImporter::class), app(BlueprintSyncer::class));

        return $this->lastFinish();
    }

    /** @return array<string, mixed> 和网关拿到的一样：走真的 sync-runs 领取接口 */
    private function claim(): array
    {
        if ($this->session === null) {
            $this->seedSession($this->current(), $this->idMap());
        }

        return $this->postJson('/api/v1/ai/sessions/'.$this->session->id.'/sync-runs', [], $this->internalHeaders())
            ->assertOk()
            ->json('data');
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $idMap
     */
    private function seedSession(array $current, array $idMap): void
    {
        $this->session = AiGenSession::query()->forceCreate([
            'company_id' => self::COMPANY,
            'user_id' => self::USER,
            'title' => '合同管理',
            'intent_text' => '合同管理',
            'mode' => 'studio',
            'stage' => 'done',
            'phase' => 'published',
            'status' => 'active',
            'target_system_app_id' => self::APP,
        ]);

        $published = AiGenBlueprint::query()->create([
            'session_id' => $this->session->id, 'stage' => 'done', 'version' => 1, 'source' => 'ai',
            'blueprint_json' => $this->published(), 'diff_json' => [], 'confirmed' => true,
        ]);
        AiGenBlueprint::query()->create([
            'session_id' => $this->session->id, 'stage' => 'done', 'version' => 2, 'source' => 'human',
            'blueprint_json' => $current, 'diff_json' => [], 'confirmed' => true,
        ]);
        $this->session->forceFill(['published_blueprint_id' => $published->id])->save();

        AiGenImportRun::query()->forceCreate([
            'session_id' => $this->session->id,
            'company_id' => self::COMPANY,
            'kind' => 'import',
            'blueprint_id' => $published->id,
            'status' => 'succeeded',
            'target_system_app_id' => self::APP,
            'id_map_json' => $idMap,
            'attempt' => 1,
        ]);
    }

    private function publishedId(): int
    {
        return (int) AiGenBlueprint::query()->where('session_id', $this->session->id)->where('version', 1)->value('id');
    }

    private function currentId(): int
    {
        return (int) AiGenBlueprint::query()->where('session_id', $this->session->id)->where('version', 2)->value('id');
    }

    private function lastRun(): AiGenImportRun
    {
        return AiGenImportRun::query()->where('kind', 'sync')->orderByDesc('id')->firstOrFail();
    }

    /** @return array{done: int, failed: int, compensated: int} */
    private function steps(): array
    {
        return app(ImportRunService::class)->syncState($this->lastRun())['steps_summary'];
    }

    /** @return array<string, string> */
    private function internalHeaders(): array
    {
        return ['X-Company-Id' => '1', 'X-User-Id' => '5', 'X-Ai-Internal-Token' => 'test-internal-token'];
    }

    private function fakePlatform(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();
            $method = $request->method();
            $body = json_decode($request->body() ?: '[]', true);
            $body = is_array($body) ? $body : [];

            if (str_contains($url, 'users.stub')) {
                return Http::response(['user_id' => 5, 'company_id' => 1, 'username' => 't'], 200);
            }

            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'readonly' => false], 200);
            }

            if (str_contains($url, 'ai.stub')) {
                return $this->selfCall($method, $url, $body);
            }

            $path = parse_url($url, PHP_URL_PATH);
            $base = $method.' '.preg_replace('/\?.*$/', '', $url);
            $this->calls[] = ['method' => $method, 'url' => preg_replace('/\?.*$/', '', $url), 'body' => $body];
            $this->seen[$base] = ($this->seen[$base] ?? 0) + 1;

            foreach ($this->failAt as $target => $times) {
                if ($base === $target && in_array($this->seen[$base], $times, true)) {
                    return Http::response(['message' => '平台拒绝：'.$path], 500);
                }
            }

            if (str_ends_with($url, '/publish') && str_contains($url, '/columns/')) {
                return $method === 'GET'
                    ? Http::response(['id' => null, 'definition_id' => null, 'status' => 0, 'scopes' => []], 200)
                    : Http::response(['id' => 1, 'status' => 1], 200);
            }

            if (str_contains($url, '/datasets/cube-menu')) {
                return Http::response(['ok' => true, 'data' => ['source_code' => 'cube_100_'.($body['column_id'] ?? 0)]], 201);
            }

            if (str_ends_with($url, '/flows/save')) {
                return Http::response(['ok' => true, 'data' => ['flow_id' => (int) ($body['flow_id'] ?? 0) ?: $this->nextId++]], 200);
            }

            if ($method === 'POST' && preg_match('#/(columns|designer/definitions|print-templates|approval-flows|approval-flows/versions|definition)$#', $path) === 1) {
                return Http::response(['id' => $this->nextId++, 'version' => 2], 201);
            }

            return Http::response(['ok' => true, 'id' => self::APP], 200);
        });
    }

    /**
     * 任务回报 ai-service（AiRunClient）：sync-runs 领取 / 收尾直接交给真的服务。
     *
     * @param  array<string, mixed>  $body
     */
    private function selfCall(string $method, string $url, array $body): mixed
    {
        if ($this->claimOverride !== null && str_ends_with($url, '/sync-runs')) {
            return Http::response(['data' => [
                'run' => ['id' => 9, 'system_app_id' => self::APP, 'id_map' => $this->idMap()],
                'blueprint' => $this->current(),
                'published_blueprint' => $this->published(),
            ] + $this->claimOverride], 200);
        }

        if (preg_match('#/sync-runs/(\d+)/finish$#', $url, $m) === 1) {
            $this->finishes[] = $body;
            $run = AiGenImportRun::query()->findOrFail((int) $m[1]);
            app(ImportRunService::class)->finishSync(
                $run,
                ImportRunStatus::from((string) $body['status']),
                $body['changes'] ?? [],
                $body['id_map'] ?? [],
                $body['errors'] ?? [],
                $body['phase_reached'] ?? null,
            );

            return Http::response(['data' => ['run' => ['id' => $run->id]]], 200);
        }

        return Http::response(['data' => []], 200);
    }

    /** @var array<int, array<string, mixed>> */
    private array $finishes = [];

    /** @return array<string, mixed> */
    private function lastFinish(): array
    {
        $this->assertNotEmpty($this->finishes, '没有把同步结果报回 ai-service');

        return end($this->finishes);
    }

    /** @return array<int, string> 平台上的写调用（去掉 GET） */
    private function writes(): array
    {
        return array_values(array_filter($this->writeSequence(), static fn (string $c): bool => ! str_starts_with($c, 'GET ')));
    }

    /** @return array<int, string> 平台调用（不含 ai-service 自己） */
    private function writeSequence(): array
    {
        return array_map(static fn (array $c): string => $c['method'].' '.$c['url'], $this->calls);
    }

    private function callCount(string $call): int
    {
        return count(array_filter($this->writeSequence(), static fn (string $c): bool => $c === $call));
    }

    /** @return array<int, array<string, mixed>> */
    private function bodiesFor(string $method, string $url): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c['body'],
            array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method && $c['url'] === $url),
        ));
    }

    /**
     * @param  array<int, array{method: string, url: string, body: array<string, mixed>}>  $calls
     * @return array<string, mixed>
     */
    private function bodyOf(array $calls, string $method, string $url): array
    {
        foreach ($calls as $call) {
            if ($call['method'] === $method && $call['url'] === $url) {
                return $call['body'];
            }
        }

        $this->fail("没有调用 {$method} {$url}");
    }

    // ---------- 蓝图 ----------

    /** @return array<string, mixed> 地址簿：同步前平台上的样子 */
    private function idMap(): array
    {
        return [
            'app' => ['id' => self::APP],
            'columns' => ['grp_sales' => 201, 'frm_contract' => 202, 'grp_old' => 205, 'frm_old' => 204],
            'definitions' => ['frm_contract' => 301, 'frm_old' => 302],
            'prints' => ['合同打印' => 401, '旧单打印' => 402],
            'flows' => ['frm_contract' => ['id' => 501, 'enabled' => true]],
            'data_flows' => [
                'contract_amount_by_month' => ['id' => 600, 'published' => true],
                'old_report' => ['id' => 601, 'published' => true],
            ],
        ];
    }

    /** @return array<string, mixed> 上次落库的蓝图 */
    private function published(): array
    {
        $field = static fn (string $code, string $label): array => ['id' => $code, 'code' => $code, 'type' => 'input', 'label' => $label];

        return [
            'app' => ['name' => '合同管理'],
            'columns' => [
                ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_contract', 'name' => '合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales'],
                ['key' => 'grp_old', 'name' => '旧分组', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_old', 'name' => '旧单', 'node_type' => 'form', 'parent_key' => 'grp_old'],
            ],
            'forms' => [
                'frm_contract' => ['formSchema' => ['title' => '合同'], 'fieldSchema' => [$field('contract_no', '合同编号'), $field('amount', '金额')], 'runtimeState' => []],
                'frm_old' => ['formSchema' => ['title' => '旧单'], 'fieldSchema' => [$field('memo', '备注')], 'runtimeState' => []],
            ],
            'print_templates' => [
                ['__columnKey' => 'frm_contract', 'form_name' => '合同', 'name' => '合同打印', 'data' => ['v' => 1]],
                ['__columnKey' => 'frm_old', 'form_name' => '旧单', 'name' => '旧单打印', 'data' => ['v' => 1]],
            ],
            'approval_flows' => [
                ['__columnKey' => 'frm_contract', 'form_name' => '合同', 'flow' => ['nodes' => [['id' => 'n1', 'name' => '主管审批']]]],
            ],
            'data_flows' => [
                $this->dataFlow('contract_amount_by_month', '合同金额月度统计', 'frm_contract', ['contract_no']),
                $this->dataFlow('old_report', '旧报表', 'frm_old', ['memo']),
            ],
        ];
    }

    /** @return array<string, mixed> 这次要同步的蓝图：各种改动都有 */
    private function current(): array
    {
        $bp = $this->published();
        $field = static fn (string $code, string $label): array => ['id' => $code, 'code' => $code, 'type' => 'input', 'label' => $label];

        $bp['app']['name'] = '合同管理（新）';
        $bp['columns'] = [
            ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_contract', 'name' => '合同台账', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales'],
            ['key' => 'frm_pay', 'name' => '付款', 'node_type' => 'form', 'parent_key' => 'grp_sales'],
        ];
        $bp['forms'] = [
            'frm_contract' => ['formSchema' => ['title' => '合同'], 'fieldSchema' => [$field('contract_no', '合同编号'), $field('amount', '金额'), $field('sign_date', '签订日期')], 'runtimeState' => []],
            'frm_pay' => ['formSchema' => ['title' => '付款'], 'fieldSchema' => [
                ['id' => 'contract', 'code' => 'contract', 'type' => 'select_data', 'label' => '合同', 'specialSettings' => ['__targetFormKey' => 'frm_contract']],
            ], 'runtimeState' => []],
        ];
        $bp['print_templates'] = [
            ['__columnKey' => 'frm_contract', 'form_name' => '合同台账', 'name' => '合同台账打印', 'data' => ['v' => 2]],
            ['__columnKey' => 'frm_pay', 'form_name' => '付款', 'name' => '付款打印', 'data' => ['v' => 1]],
        ];
        $bp['approval_flows'] = [
            ['__columnKey' => 'frm_contract', 'form_name' => '合同台账', 'flow' => ['nodes' => [['id' => 'n1', 'name' => '经理审批']]]],
        ];
        $bp['data_flows'] = [
            $this->dataFlow('contract_amount_by_month', '合同金额月度统计', 'frm_contract', ['contract_no', 'amount']),
        ];

        return $bp;
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<string, mixed>
     */
    private function dataFlow(string $code, string $name, string $columnKey, array $codes): array
    {
        return [
            '__columnKey' => $columnKey,
            'form_name' => $name,
            'pattern_code' => $code,
            'name' => $name,
            'schedule' => 'daily_1',
            'data' => [
                'nodes' => [
                    ['client_id' => 'n_input', 'type' => 'input', 'name' => '输入', 'config' => ['dataset_code' => '{{cube:'.$columnKey.'}}', 'select_field_codes' => $codes]],
                    ['client_id' => 'n_output', 'type' => 'output', 'name' => '输出', 'config' => ['dataset_name' => $name]],
                ],
                'edges' => [['from_client_id' => 'n_input', 'to_client_id' => 'n_output']],
            ],
        ];
    }
}

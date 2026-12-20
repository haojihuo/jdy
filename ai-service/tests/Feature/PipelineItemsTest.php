<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnStream;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 字段那一格「一张做完就落地一张」。
 *
 * 用户看到的不该是进度条转十分钟然后几十张表单一起出现，而是目录树一张张打勾、
 * 画布跳到刚做好的那张。实现上靠三件事：每张表单完成即写工作蓝图（读接口优先用它）、
 * 进度快照记一笔 item、回合事件流推一条 item_done。
 */
class PipelineItemsTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** 工作台会话，目录已确认，两张表单都还没有字段 */
    private function sessionAtFields(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '做一套采购管理系统', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'purchase',
            'app' => ['name' => '采购管理'],
            'modules' => [['key' => 'supplier', 'name' => '供应商', 'selected' => true]],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '采购管理'],
            'columns' => [
                ['key' => 'grp_base', 'name' => '基础数据', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_supplier', 'name' => '供应商档案', 'node_type' => 'form', 'parent_key' => 'grp_base', 'order' => 2, 'module' => 'supplier'],
                ['key' => 'frm_order', 'name' => '采购订单', 'node_type' => 'flow_form', 'parent_key' => 'grp_base', 'order' => 3, 'module' => 'supplier'],
            ],
        ]), 42);
        $sessions->confirmStage($session, 42);

        return $session->refresh();
    }

    private function formJson(string $title): array
    {
        return [
            'title' => $title,
            'fields' => [
                ['key' => 'name', 'label' => '名称', 'type' => 'input_text', 'required' => true],
                ['key' => 'code', 'label' => '编号', 'type' => 'serial_number'],
                ['key' => 'owner', 'label' => '负责人', 'type' => 'member_picker'],
                ['key' => 'amount', 'label' => '金额', 'type' => 'money'],
                ['key' => 'signed_at', 'label' => '日期', 'type' => 'date'],
            ],
        ];
    }

    /** 表单做到一半按停止：后台手里的旧副本接着写进度，不能把停止标记盖掉 */
    public function test_stop_survives_progress_written_from_a_stale_copy(): void
    {
        $worker = $this->sessionAtFields();
        PipelineProgress::queued($worker, 42);
        PipelineProgress::stageStarted($worker, Stage::Fields, 2);
        PipelineProgress::itemDone($worker, Stage::Fields, 'frm_supplier', '供应商档案');

        $browser = AiGenSession::query()->findOrFail($worker->id);
        $late = AiGenSession::query()->findOrFail($worker->id);
        PipelineProgress::itemDone($worker, Stage::Fields, 'frm_order', '采购订单');
        PipelineProgress::requestStop($browser);

        // 停止也不能反过来抹掉刚做完的那一张
        $this->assertCount(2, AiGenSession::query()->findOrFail($worker->id)->progress_json['items']);

        PipelineProgress::itemDone($late, Stage::Fields, 'frm_order', '采购订单');
        PipelineProgress::stageDone($worker, Stage::Fields, 3);

        $this->assertTrue(PipelineProgress::stopRequested(AiGenSession::query()->findOrFail($worker->id)));

        // 下一次重新开始时标记要清掉，否则接着生成会立刻又停
        PipelineProgress::queued($worker, 42);
        $this->assertFalse(PipelineProgress::stopRequested($worker));
    }

    public function test_each_finished_form_lands_in_the_working_blueprint_and_the_turn(): void
    {
        $session = $this->sessionAtFields();
        $blueprints = app(BlueprintRepository::class);

        PipelineProgress::queued($session, 42);
        PipelineProgress::stageStarted($session->refresh(), Stage::Fields, 2);

        $this->deepseek->pushJson($this->formJson('供应商档案'))->pushJson($this->formJson('采购订单'));

        $seenWorking = [];

        // 每张表单一完成，别的请求（读接口）此刻应该已经能看到它
        $this->deepseek->afterFulfilled = function () use (&$seenWorking, $session, $blueprints): void {
            $fresh = AiGenSession::query()->findOrFail($session->id);
            $seenWorking[] = count($blueprints->latest($fresh)->forms());
        };

        $turn = TurnStream::begin($session, 'pipeline', ['label' => '正在生成']);

        TurnContext::run($turn, function () use ($session): void {
            app(FieldsService::class)->generate($session->refresh());
        });
        $turn->finish();

        $session->refresh();

        // 过程中工作蓝图逐张增长；结束时正式版本落库，工作蓝图清空
        $this->assertNotEmpty($seenWorking);
        $this->assertSame(count($seenWorking), count(array_filter($seenWorking)), '每次有表单完成后读到的蓝图都该含有已完成的表单');
        $this->assertNull($session->working_json);
        $this->assertCount(2, $blueprints->latest($session)->forms());

        // 进度快照：两条 item、字段这一格记满、百分比按权重折算
        $progress = PipelineProgress::present($session);
        $this->assertCount(2, $progress['items']);
        $this->assertSame(['frm_supplier', 'frm_order'], array_column($progress['items'], 'key'));
        $this->assertSame('form', $progress['items'][0]['kind']);
        $this->assertSame(2, $progress['stages'][0]['done_items']);
        $this->assertGreaterThanOrEqual(60, $progress['percent']);
        $this->assertLessThan(100, $progress['percent']);

        // 回合事件流：两条 item_done，带表单名，前端据此打勾与跳转
        $items = AiGenTurnEvent::query()
            ->where('session_id', $session->id)
            ->where('event', 'item_done')
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $items);
        $this->assertSame('fields', $items[0]->payload_json['stage']);
        $this->assertSame('供应商档案', $items[0]->payload_json['name']);
        $this->assertTrue($items[0]->payload_json['ok']);
    }

    /** 契约 37：画完一张时按了停止，没派出去的那张不再调模型；已画好的留着，没画的不记成失败，下次只补它 */
    public function test_stop_midway_sends_no_more_forms_to_the_model(): void
    {
        $session = $this->sessionAtFields();
        config(['ai_generation.fields_concurrency' => 1]);
        PipelineProgress::queued($session, 42);
        PipelineProgress::stageStarted($session->refresh(), Stage::Fields, 2);
        $this->deepseek->respondWith(function () use ($session): array {
            PipelineProgress::requestStop(AiGenSession::query()->findOrFail($session->id));

            return $this->formJson('供应商档案');
        });
        app(FieldsService::class)->generate($session->refresh());
        $this->assertCount(1, $this->deepseek->calls);
        $blueprint = app(BlueprintRepository::class)->latest($session->refresh());
        $this->assertSame(['frm_supplier'], array_keys($blueprint->forms()));
        $this->assertSame([], (array) $blueprint->get('field_failures', []));
    }

    public function test_working_blueprint_is_preferred_until_a_version_is_saved(): void
    {
        $session = $this->sessionAtFields();
        $blueprints = app(BlueprintRepository::class);

        $base = $blueprints->latest($session);
        $this->assertSame([], $base->forms());

        $working = $base->with('forms', ['frm_supplier' => ['title' => '供应商档案', 'fields' => []]]);
        $blueprints->saveWorking($session, $working);

        $this->assertArrayHasKey('frm_supplier', $blueprints->latest($session->refresh())->forms());

        // 正式版本一落库，工作蓝图让位
        $blueprints->save($session, Stage::Fields, $base, 'ai', 42);

        $this->assertNull($session->refresh()->working_json);
        $this->assertSame([], $blueprints->latest($session)->forms());
    }
}

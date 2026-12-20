<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Jobs\RunClarifyJob;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 狠测报告 20261217 · P5（会话 36 物业报修，原话复现，假模型）：
 *  - 追问卡摆着时打字说「按你说的来」「直接弄吧」，按卡片推荐往下走，不再重出一张卡（每次 2 次调用）；
 *  - 打字答了卡上的题，按他答的选；
 *  - 「楼栋那些不用弄」「返修…别另开」「就报修、派单、回访」是硬约束：卡上不勾，目录里模型给了也裁掉，并告诉客户。
 */
class ClarifyTypedReplyTest extends TestCase
{
    use RefreshDatabase;

    private const S36_1 = '我们是个物业公司 管着三个小区，业主报修现在都是打电话给前台 前台拿本子记，然后派给维修师傅，修完了也没人回访，经常扯皮。想弄个系统管起来';

    private const S36_2 = '楼栋那些不用弄 业主档案也先不要，太麻烦。就报修、派单、回访，完工那个跟派单放一起吧。师傅基本是固定的 一个小区一个师傅';

    private const S36_3 = '别的都按你说的来，返修是有的，返修就在原来那张单上记 别另开';

    private const S36_4 = '怎么又问一遍。。我说了按你说的来，直接弄吧';

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        Storage::fake('local');
        Sleep::fake();
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    public function test_typing_agreement_moves_on_and_the_scope_is_held(): void
    {
        $id = $this->withCard();

        // 第二句：说了范围，没点头 → 重新理解一次（还是会出卡），但卡上按他划的范围勾
        $this->deepseek->pushJson($this->clarifyPayload());
        $this->send($id, self::S36_2, 'c-2')->assertJsonPath('data.turn.kind', 'clarify');
        $on = $this->selectedModules($id);
        $this->assertSame(['repair', 'dispatch', 'visit'], $on, '楼栋、业主档案、返修不勾');
        $this->assertStringContainsString('客户亲口划定的范围', json_encode(end($this->deepseek->calls)['messages'], JSON_UNESCAPED_UNICODE), '范围也写进提示词');

        // 第三句：点头 + 一句要求 → 不再出卡，按推荐往下走，直接规划目录
        $calls = count($this->deepseek->calls);
        $this->deepseek->pushJson($this->outlinePayload())->pushJson($this->outlinePayload());
        $this->send($id, self::S36_3, 'c-3')
            ->assertJsonPath('data.turn.kind', 'review')
            ->assertJsonPath('data.turn.status', 'done');

        $session = AiGenSession::query()->find($id);
        $this->assertStringContainsString('别另开', (string) $session->intent_text, '要求并进需求');
        $this->assertSame(Stage::Outline, $session->stage);
        $this->assertSame($calls + 1, count($this->deepseek->calls), '只调了规划目录那一次，没有重出追问卡');

        // 目录：模型还是给了「返修登记」「楼栋房源」，按客户的话裁掉，并告诉他
        $names = array_column(app(BlueprintRepository::class)->latest($session)->formColumns(), 'name');
        $this->assertSame(['报修单', '派单与完工', '回访记录'], $names);
        $told = AiGenMessage::query()->where('session_id', $id)->where('role', 'system')->where('content', 'like', '%没有建%')->value('content');
        $this->assertNotNull($told);
        $this->assertStringContainsString('返修登记', $told);
        $this->assertStringContainsString('楼栋房源', $told);
    }

    public function test_complaint_plus_agreement_goes_on_without_a_new_card(): void
    {
        $id = $this->withCard();
        Queue::fake();

        $this->send($id, self::S36_4, 'c-4')->assertStatus(202);

        Queue::assertPushed(RunClarifyJob::class, static fn (RunClarifyJob $job): bool => $job->action === RunClarifyJob::ACTION_REVIEW);
        Queue::assertNotPushed(RunClarifyJob::class, static fn (RunClarifyJob $job): bool => $job->action === RunClarifyJob::ACTION_GENERATE);
        $session = AiGenSession::query()->find($id);
        $this->assertTrue($session->turn_json['meta']['adopt'] ?? false);
        $this->assertStringNotContainsString('又问一遍', (string) $session->intent_text, '光点头、抱怨的话不并进需求');
    }

    public function test_more_requirements_without_agreement_still_re_understand(): void
    {
        $id = $this->withCard();
        Queue::fake();

        $this->send($id, self::S36_2, 'c-5')->assertStatus(202);

        Queue::assertPushed(RunClarifyJob::class, static fn (RunClarifyJob $job): bool => $job->action === RunClarifyJob::ACTION_GENERATE);
    }

    public function test_a_typed_answer_is_used_instead_of_the_recommendation(): void
    {
        $id = $this->withCard();
        Queue::fake();

        $this->send($id, '材料要逐行登记，别的按你说的来', 'c-6');

        Queue::assertPushed(RunClarifyJob::class, static fn (RunClarifyJob $job): bool => $job->action === RunClarifyJob::ACTION_REVIEW);
        $session = AiGenSession::query()->find($id);
        $typed = $session->turn_json['meta']['typed_answers'] ?? null;
        $this->assertSame(['material' => ['rows']], $typed);

        // 任务里按推荐填答案时，打了字的那道题按他答的
        app(ClarifyService::class)->adoptRecommended($session, false, 42, $typed);

        $clarify = app(BlueprintRepository::class)->latest($session->refresh());
        $this->assertSame(['rows'], $clarify->answers()['material']);
        $this->assertSame(['front'], $clarify->answers()['visit'], '没答的题按推荐');
        $this->assertSame(['rows'], $clarify->get('chosen_answers')['material'] ?? null, '打字答的算他自己选的');
        $this->assertArrayNotHasKey('visit', (array) $clarify->get('chosen_answers'));
    }

    // ---------------------------------------------------------------------

    private function withCard(): int
    {
        $id = (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers())->json('data.id');
        $this->deepseek->pushJson($this->clarifyPayload());
        $this->send($id, self::S36_1, 'c-1')->assertJsonPath('data.turn.kind', 'clarify')->assertJsonPath('data.turn.status', 'done');

        return $id;
    }

    /** @return list<string> */
    private function selectedModules(int $id): array
    {
        $blueprint = app(BlueprintRepository::class)->latest(AiGenSession::query()->find($id));

        return array_values(array_map(static fn (array $m): string => (string) $m['key'], array_filter($blueprint->modules(), static fn (array $m): bool => (bool) ($m['selected'] ?? true))));
    }

    private function send(int $session, string $text, string $client)
    {
        return $this->postJson("/api/v1/ai/sessions/{$session}/chat?async=1", ['text' => $text, 'client_id' => $client], $this->headers())->assertStatus(202);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    private function clarifyPayload(): array
    {
        return [
            'thinking' => '物业报修。', 'domain' => 'other', 'app' => ['name' => '物业报修管理'], 'summary' => '报修、派单、回访。',
            'modules' => [
                ['key' => 'building', 'name' => '楼栋房源', 'recommended' => true],
                ['key' => 'owner', 'name' => '业主档案', 'recommended' => true],
                ['key' => 'repair', 'name' => '报修受理', 'recommended' => true],
                ['key' => 'dispatch', 'name' => '派单与完工', 'recommended' => true],
                ['key' => 'rework', 'name' => '返修登记', 'recommended' => true],
                ['key' => 'visit', 'name' => '回访评价', 'recommended' => true],
            ],
            'questions' => [
                ['key' => 'material', 'title' => '维修用的材料要记吗？', 'type' => 'single', 'options' => [
                    ['key' => 'no', 'label' => '不用记', 'recommended' => true],
                    ['key' => 'rows', 'label' => '要逐行登记'],
                ]],
                ['key' => 'visit', 'title' => '回访谁来做？', 'type' => 'single', 'options' => [
                    ['key' => 'front', 'label' => '前台', 'recommended' => true],
                    ['key' => 'leader', 'label' => '主管'],
                ]],
            ],
        ];
    }

    private function outlinePayload(): array
    {
        return [
            'thinking' => '三张单。', 'app' => ['name' => '物业报修管理'],
            'columns' => [
                ['key' => 'grp_repair', 'name' => '报修', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_repair', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp_repair', 'module' => 'repair'],
                ['key' => 'frm_dispatch', 'name' => '派单与完工', 'node_type' => 'flow_form', 'parent_key' => 'grp_repair', 'module' => 'dispatch'],
                ['key' => 'frm_rework', 'name' => '返修登记', 'node_type' => 'form', 'parent_key' => 'grp_repair', 'module' => 'dispatch'],
                ['key' => 'frm_visit', 'name' => '回访记录', 'node_type' => 'form', 'parent_key' => 'grp_repair', 'module' => 'visit'],
                ['key' => 'grp_base', 'name' => '基础资料', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_building', 'name' => '楼栋房源', 'node_type' => 'form', 'parent_key' => 'grp_base', 'module' => 'repair'],
            ],
        ];
    }
}

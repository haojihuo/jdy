<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 小白在方案卡还在时说的话（小白实测第 1a、1b、6b 句）：
 * 「行吧先这样」「不是说行了吗你直接弄啊」都算同意，不再出一版新方案；
 * 「可以就这么办吧，另外……」先落方案，再办追加的那件事；「算了吧」算放弃。
 * 模型用假模型：认得出同意时一次都不该调。
 */
class XiaobaiChatTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function sessionWithProposal(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '门店巡检整改', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'other', 'app' => ['name' => '门店巡检'], 'modules' => [['key' => 'inspect', 'name' => '巡检']],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '门店巡检'],
            'columns' => [
                ['key' => 'grp_store', 'name' => '门店', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_inspect', 'name' => '巡检记录', 'node_type' => 'form', 'parent_key' => 'grp_store', 'order' => 2],
                ['key' => 'frm_fix', 'name' => '整改单', 'node_type' => 'flow_form', 'parent_key' => 'grp_store', 'order' => 3],
            ],
        ]), 42);

        $this->deepseek->pushJson([
            'analysis' => '整改单改成先分派再整改。',
            'assumptions' => ['分派由区域经理来做'],
            'questions' => [],
            'plan' => ['summary' => '加一张分派记录', 'items' => [['title' => '分派记录', 'detail' => '区域经理先派给店长']]],
            'ops' => [['op' => 'add_form', 'key' => 'frm_assign', 'name' => '整改分派', 'nodeType' => 'form', 'parentKey' => 'grp_store', 'purpose' => '区域经理先派单']],
        ]);
        app(ProposalService::class)->propose($session->refresh(), '改一下流程，我要的是先分派后整改', [], 42);

        return $session->refresh();
    }

    public function test_spoken_okays_accept_the_card_without_another_proposal(): void
    {
        foreach (['行吧先这样', '不是说行了吗，你直接弄啊', '可以就这么办吧', '都行', '你看着办', '随便', '都好', '你看着来', '听你的'] as $said) {
            $session = $this->sessionWithProposal();
            $calls = count($this->deepseek->calls);

            $out = app(ChatService::class)->chat($session, $said, [], 42);

            $this->assertSame('accepted', $out['kind'], $said);
            $this->assertCount($calls, $this->deepseek->calls, $said.'：同意不该再调模型、再出一版方案');
            $this->assertSame(1, AiGenProposal::query()->where('session_id', $session->id)->count(), $said);
        }
    }

    public function test_okay_and_one_more_thing_accepts_then_handles_the_extra(): void
    {
        $session = $this->sessionWithProposal();

        // 追加的那件事走正常的意图分流和修改：假模型按提示词认是哪一步
        $this->deepseek->respondWith(static function (array $messages): ?array {
            $system = (string) ($messages[0]['content'] ?? '');

            return str_contains($system, '意图分类器')
                ? ['intent' => 'quick_edit', 'confidence' => 0.9, 'reason' => '只改整改单']
                : ['reply' => '整改单改名叫整改复查单了。', 'needs_clarification' => false, 'ops' => [['op' => 'rename_column', 'key' => 'frm_fix', 'name' => '整改复查单']]];
        });

        $out = app(ChatService::class)->chat($session, '可以就这么办吧，另外整改单改叫整改复查单', [], 42);

        $this->assertSame('accepted', $out['accepted']['kind']);
        $this->assertSame('edit', $out['kind']);
        $this->assertSame(AiGenProposal::STATUS_ACCEPTED, AiGenProposal::query()->where('session_id', $session->id)->first()->status);
        $this->assertStringContainsString('整改复查单', $out['reply']);

        $names = array_column(app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latest($session->refresh())->columns(), 'name');
        $this->assertContains('整改分派', $names, '方案先落了');
        $this->assertContains('整改复查单', $names, '追加的那件事也办了');
    }

    public function test_never_mind_drops_the_card(): void
    {
        $session = $this->sessionWithProposal();

        $out = app(ChatService::class)->chat($session, '算了吧', [], 42);

        $this->assertSame('rejected', $out['kind']);
        $this->assertSame(AiGenProposal::STATUS_REJECTED, AiGenProposal::query()->where('session_id', $session->id)->first()->status);
    }

    public function test_okay_without_a_card_costs_nothing(): void
    {
        $session = $this->sessionWithProposal();
        app(ChatService::class)->chat($session, '算了', [], 42);
        $calls = count($this->deepseek->calls);

        $out = app(ChatService::class)->chat($session->refresh(), '行吧先这样', [], 42);

        $this->assertSame('question', $out['kind']);
        $this->assertStringContainsString('先这样', $out['reply']);
        $this->assertCount($calls, $this->deepseek->calls);
    }

    /** 直接提问「能不能到期提醒」：回答带上资料库的能力说明（C 组 PlatformFacts），口径和资料库一致 */
    public function test_a_question_about_reminders_is_answered_from_the_knowledge_base(): void
    {
        $session = $this->sessionWithProposal();
        app(ChatService::class)->chat($session, '算了', [], 42);
        $entry = \App\Domain\Expert\PlatformFacts::find('message.date-remind');
        $this->assertNotNull($entry, '资料库里要有到期提醒这一条');

        $this->deepseek->respondWith(static function (array $messages) use ($entry): ?array {
            $user = (string) ($messages[1]['content'] ?? '');

            // 假模型只照提示词里的资料库说明回答：说明里有什么，回答就是什么
            return str_contains($user, (string) $entry['title'])
                ? ['reply' => '能做，'.$entry['summary'].'这个要在系统发布后到消息推送里设。']
                : ['reply' => '这个我说不准。'];
        });

        $out = app(ChatService::class)->chat($session->refresh(), '合同快到期了能自动提醒我吗', [], 42);

        $this->assertSame('question', $out['kind']);
        $prompt = (string) $this->deepseek->calls[array_key_last($this->deepseek->calls)]['messages'][1]['content'];
        $this->assertStringContainsString('和这句话相关的平台能力', $prompt);
        $this->assertStringContainsString((string) $entry['title'], $prompt);
        $this->assertStringContainsString('基础版', $out['reply']);
        $this->assertStringNotContainsString('说不准', $out['reply']);
    }
}

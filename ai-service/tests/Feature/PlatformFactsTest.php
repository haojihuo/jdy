<?php

namespace Tests\Feature;

use App\Domain\Expert\PlainReply;
use App\Domain\Expert\PlatformFacts;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Prompt\PlatformPrimer;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Http\Presenters\GenerationPresenter;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 平台能力说明只有一份：教程资料库（product/41 · 5.1）。生成、改系统、出方案拿到的说法要和资料库一致，
 * 做不到时给替代办法而不是「找技术支持」（5.4）。全程用假模型。
 */
class PlatformFactsTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        PlatformFacts::flush();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    public function test_the_whole_library_is_loaded(): void
    {
        $stats = PlatformFacts::stats();

        $this->assertSame(17, $stats['modules']);
        $this->assertGreaterThanOrEqual(600, $stats['entries']);

        foreach (PlatformFacts::CORE as $id) {
            $this->assertNotNull(PlatformFacts::find($id), "常用条目 {$id} 在资料库里找不到");
        }
        foreach ([...array_keys(PlatformFacts::STUDIO_NOTES), ...array_keys(PlatformFacts::STUDIO_OVERRIDES)] as $id) {
            $this->assertNotNull(PlatformFacts::find($id), "工作台补充 {$id} 在资料库里找不到");
        }
    }

    /** 以前平台说明写「定时任务、推送做不到」，资料库写「按日期到期提醒，基础版及以上支持」，两边打架 */
    public function test_the_primer_no_longer_contradicts_the_library_on_reminders(): void
    {
        $primer = PlatformPrimer::capabilities();
        $forbidden = mb_substr($primer, (int) mb_strpos($primer, '【平台不能做的'), (int) mb_strpos($primer, '【平台能力说明') - (int) mb_strpos($primer, '【平台不能做的'));

        $this->assertStringNotContainsString('定时任务', $forbidden);
        $this->assertStringNotContainsString('微信推送', $forbidden);
        $this->assertStringContainsString('「合同、证件到期前自动提醒」部分能做（基础版及以上）', $primer);
        $this->assertStringContainsString('启用之前已有的单据不会自动补提醒', $primer);
        $this->assertStringContainsString('「能不能按人或角色控制某个字段可见、可改」做不到', $primer);
        // 不要再出现「到期提醒：已提醒 / 未提醒」这种手填项冒充提醒
        $this->assertStringContainsString('不要为了它们去加「是否已提醒」', $primer);
    }

    public function test_colloquial_questions_find_the_right_entry(): void
    {
        $cases = [
            '能不能到期提醒' => 'message.date-remind',
            '整改快到期了提前一天告诉我' => 'message.date-remind',
            '合同快到期了提前一个月告诉我' => 'message.date-remind',
            '店长只看自己店的' => 'data.publish-form',
            '整改费用店长看不到' => 'form.field-permission',
            '权限管理在哪 我不会弄' => 'data.publish-form',
            '每个月自动给我出个数，哪个店问题最多' => 'integration.scheduled-jobs',
            '超时没审批自动提醒' => 'approval.timeout',
            '开单就扣库存' => 'integration.inventory-auto',
            '能不能发短信通知' => 'message.sms-notice',
        ];

        foreach ($cases as $text => $id) {
            $found = array_column(PlatformFacts::relevant($text, 3), 'id');
            $this->assertContains($id, $found, "「{$text}」没找到 {$id}，找到的是 ".implode('、', $found));
        }

        // 套餐账单、应用市场这类和搭系统无关的不进来
        foreach (PlatformFacts::relevant('能不能到期提醒', 4) as $entry) {
            $this->assertStringStartsNotWith('billing.', $entry['id']);
        }
    }

    public function test_can_it_remind_before_the_due_date_gets_an_honest_answer(): void
    {
        $block = PlatformFacts::block('能不能到期提醒');

        $this->assertStringContainsString('部分能做（基础版及以上）', $block);
        $this->assertStringContainsString('按表单里的日期字段', $block);
        $this->assertStringContainsString('替代办法：', $block);
        $this->assertStringContainsString('入口：打开消息推送设置', $block);
        $this->assertStringContainsString('不要只说「找技术支持」', $block);
        $this->assertStringContainsString('不要假装已经做了', $block);

        $visibility = PlatformFacts::block('店长只看自己店的');
        $this->assertStringContainsString('「表单权限」', $visibility);
        $this->assertStringContainsString('添加并管理本部门数据', $visibility);
    }

    /**
     * 复测 R4：模型说「AI 系统设置 → 表单权限」，资料库那条又写「CUBE系统设置 → 发布表单 → 内部权限」，两个入口打架。
     * 交接单第 3 节核实过的条目按代码事实覆盖；其余条目里手工系统的入口也换成 AI 系统的入口。
     */
    public function test_only_the_ai_system_entrance_is_given_for_who_sees_what(): void
    {
        foreach (['店长只看自己店的', '销售只能看自己的客户', '权限管理在哪'] as $text) {
            $block = PlatformFacts::block($text);
            $this->assertStringContainsString('AI 系统设置', $block, $text);
            $this->assertStringNotContainsString('内部权限', $block, $text);
            $this->assertDoesNotMatchRegularExpression('/(打开|进入)「基础设置」→「CUBE系统设置」|入口：[^。]*CUBE/u', $block, $text);

            $how = PlatformFacts::howTo($text);
            $this->assertStringNotContainsString('CUBE', $how, $text);
        }

        $entry = PlatformFacts::studio('data.publish-form');
        $this->assertSame(['AI 系统设置', '内部组织'], array_column($entry['nav'], 'label'));
        $this->assertStringContainsString('全员 · 添加并管理本人数据', $entry['summary']);
        $this->assertStringContainsString('CUBE系统设置', json_encode(PlatformFacts::find('data.publish-form'), JSON_UNESCAPED_UNICODE), '资料库原文不动，只在生成这一层改');
    }

    /** A 组已支持 set_node_fields：审批某一步看不到哪项，对话里能改了；谁能看哪些单子的入口和 A 组兜底段一致 */
    public function test_field_visibility_note_matches_what_the_conversation_can_do_now(): void
    {
        $block = PlatformFacts::block('复查那一步别让他看到整改费用');
        $this->assertStringContainsString('可以直接在对话里跟 AI 说', $block);
        $this->assertStringNotContainsString('对话里也改不了', $block);
        $this->assertStringContainsString('「AI 系统设置」的系统卡片上点「表单权限」', PlatformFacts::STUDIO_NOTES['form.field-permission']);
    }

    /**
     * 核实过（交接单第 12 节）：AI 生成的系统发布后，消息推送设置和二维码设置都能选到它的单据，
     * 所以这两个入口在工作台里照资料库原样给，不能被「CUBE系统设置」那套替换误伤。
     */
    public function test_message_push_and_qr_code_entrances_stay_as_the_library_says(): void
    {
        $remind = PlatformFacts::studio('message.date-remind');
        $this->assertSame(['打开消息推送设置'], array_column($remind['nav'], 'label'));
        $this->assertStringContainsString('「表单日期提醒」', implode('；', $remind['steps']));

        $qr = PlatformFacts::studio('message.qr-fill');
        $this->assertSame(['打开二维码设置'], array_column($qr['nav'], 'label'));
        $this->assertStringContainsString('二维码设置', implode('；', $qr['steps']));
    }

    /** 所有条目在工作台里的步骤和入口都不再把人带去「CUBE系统设置」（AI 生成的系统在那里是隐藏的） */
    public function test_no_entry_sends_the_user_to_the_manual_system_settings(): void
    {
        foreach (array_keys(PlatformFacts::entries()) as $id) {
            $entry = PlatformFacts::studio($id);
            if ($entry === null) {
                continue;
            }
            $route = json_encode([$entry['steps'] ?? [], $entry['nav'] ?? [], $entry['alternatives'] ?? []], JSON_UNESCAPED_UNICODE);
            $this->assertDoesNotMatchRegularExpression('/CUBE ?系统设置|cube-system|栏目配置|内部权限/u', $route, $id);
        }
    }

    /** 复测 R3：模型说「在『AI 系统设置』里按门店汇总」，没有这个功能 */
    public function test_monthly_numbers_point_to_the_conversation_not_a_made_up_setting(): void
    {
        $block = PlatformFacts::block('每个月自动给我出个数，哪个店问题最多');
        $this->assertStringContainsString('按门店统计每月的问题数', $block);
        $this->assertStringContainsString('「AI 系统设置」里没有统计', $block);

        $primer = PlatformPrimer::capabilities();
        $this->assertStringContainsString('不要编出「AI 系统设置」里没有的设置', $primer);
        $this->assertStringContainsString('「可见成员」「表单权限」「打开工作台」「AI问数」「产品编辑」', $primer);
    }

    /** 交接单第 3 节第 8、9 条：出处失效、没核实的条目工作台里不引用 */
    public function test_unverified_entries_are_never_quoted(): void
    {
        foreach (PlatformFacts::UNVERIFIED as $id) {
            $this->assertNotNull(PlatformFacts::find($id), $id.' 资料库里还在');
            $this->assertNull(PlatformFacts::studio($id), $id);
        }
        foreach (['支付宝微信怎么付款', '服务商能不能看客户的数据', '怎么付款'] as $text) {
            $ids = array_column(PlatformFacts::relevant($text, 6), 'id');
            $this->assertSame([], array_intersect($ids, PlatformFacts::UNVERIFIED), $text);
        }
    }

    /** 复测 R2：「表单日期提醒」被换成了界面上没有的「单据日期提醒」 */
    public function test_menu_and_button_names_survive_the_plain_words_rewrite(): void
    {
        $text = '这个提醒要在发布后到「基础设置 → 消息推送设置」里配：提醒类型选「表单日期提醒」，业务场景选这张表单。审批在「审批流设置」里看，权限在「AI 系统设置」的「表单权限」里调。';
        $out = PlainReply::rewrite($text)['text'];

        foreach (['「表单日期提醒」', '「审批流设置」', '「AI 系统设置」', '「表单权限」', '消息推送设置'] as $name) {
            $this->assertStringContainsString($name, $out);
        }
        $this->assertStringContainsString('业务场景选这张单据', $out, '界面名以外的技术词照常换');
        $this->assertStringNotContainsString('单据日期提醒', $out);

        // 资料库里的叫法自动进名单：「字段唯一」是表单设计里的开关名
        $this->assertStringContainsString('「字段唯一」', PlainReply::rewrite('打开「字段唯一」就不能重复')['text']);
    }

    public function test_the_proposal_prompt_carries_the_capability_facts(): void
    {
        $session = $this->studioWithOutline();
        $this->deepseek->pushJson([
            'analysis' => '到期提醒要在发布后到消息推送设置里配。',
            'assumptions' => [],
            'questions' => [],
            'plan' => ['summary' => '说明到期提醒在哪设', 'items' => []],
            'ops' => [],
        ]);

        try {
            app(ProposalService::class)->propose($session, '整改快到期了提前一天告诉我', [], 42);
        } catch (\Throwable) {
            // 方案本身成不成不是这里要测的：只看发给模型的提示词
        }

        $this->assertNotEmpty($this->deepseek->calls);
        $prompt = implode("\n", array_map(static fn (array $m): string => (string) ($m['content'] ?? ''), $this->deepseek->calls[0]['messages']));

        $this->assertStringContainsString('「合同、证件到期前自动提醒」部分能做（基础版及以上）', $prompt);
        $this->assertStringContainsString('【做不到时怎么说】', $prompt);
    }

    public function test_messages_are_presented_in_business_words_with_the_original_kept_for_tech_details(): void
    {
        $session = $this->studioWithOutline();
        $user = AiGenMessage::query()->create([
            'session_id' => $session->id, 'turn_id' => 't-1', 'stage' => Stage::Outline->value, 'role' => 'user',
            'is_conversation' => true, 'content' => '能不能让他们只能选不能乱写',
        ]);
        $reply = AiGenMessage::query()->create([
            'session_id' => $session->id, 'turn_id' => 't-1', 'stage' => Stage::Outline->value, 'role' => 'system',
            'is_conversation' => true, 'content' => '您是指哪个表单上的哪些字段要改成只能从选项里选、不能手动输入呢？',
        ]);

        $presenter = app(GenerationPresenter::class);
        $out = $presenter->message($reply);

        $this->assertSame('您是指哪张单子上的哪些填写项要改成只能从选项里选、不能手动输入呢？', $out['content']);
        $this->assertSame('您是指哪个表单上的哪些字段要改成只能从选项里选、不能手动输入呢？', $out['tech_content']);
        // 用户自己的话原样
        $this->assertSame('能不能让他们只能选不能乱写', $presenter->message($user)['content']);
        $this->assertArrayNotHasKey('tech_content', $presenter->message($user));
    }

    /** 实测第 4b 句：用户问「权限管理在哪」，AI 只叫他去找技术支持 */
    public function test_a_reply_that_only_says_ask_support_gets_the_platform_way_added(): void
    {
        $session = $this->studioWithOutline();
        AiGenMessage::query()->create([
            'session_id' => $session->id, 'turn_id' => 't-2', 'stage' => Stage::Outline->value, 'role' => 'user',
            'is_conversation' => true, 'content' => '权限管理在哪 我不会弄',
        ]);
        $reply = AiGenMessage::query()->create([
            'session_id' => $session->id, 'turn_id' => 't-2', 'stage' => Stage::Outline->value, 'role' => 'system',
            'is_conversation' => true, 'content' => '这个我确实说不准，建议直接找平台的技术支持或管理员问一下入口位置，这块我帮不上忙，不敢乱指路。',
        ]);

        $out = app(GenerationPresenter::class)->message($reply);

        $this->assertStringContainsString('在平台里可以自己这样做', $out['content']);
        $this->assertStringContainsString('「表单权限」', $out['content']);
        $this->assertStringContainsString('AI 系统设置', $out['content']);
    }

    public function test_the_proposal_card_is_presented_in_business_words(): void
    {
        $session = $this->studioWithOutline();
        $proposal = \App\Models\AiGenProposal::query()->create([
            'session_id' => $session->id,
            'version' => 1,
            'status' => \App\Models\AiGenProposal::STATUS_PENDING,
            'instruction' => '店长说要填的东西太多了',
            'analysis_json' => ['analysis' => '给整改单减负：调整审批流节点上的字段。', 'assumptions' => ['驾驶舱不动']],
            'plan_json' => ['summary' => '整改单减负', 'items' => [['title' => '复查字段设为只读', 'detail' => '子表单不动']]],
            'questions_json' => [['id' => 'q1', 'text' => '哪个表单先改？', 'options' => ['整改单'], 'recommended' => '整改单']],
            'ops_json' => [],
        ]);

        $card = app(GenerationPresenter::class)->proposal($proposal);

        $this->assertSame('给整改单减负：调整审批步骤上的填写项。', $card['analysis']);
        $this->assertSame(['经营看板不动'], $card['assumptions']);
        $this->assertSame('复查填写项设为只读', $card['plan']['items'][0]['title']);
        $this->assertSame('明细不动', $card['plan']['items'][0]['detail']);
        $this->assertSame('哪张单子先改？', $card['questions'][0]['text']);
        $this->assertSame(['整改单'], $card['questions'][0]['options']);
        $this->assertSame('给整改单减负：调整审批流节点上的字段。', $card['tech']['analysis']);
    }

    private function studioWithOutline(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '门店巡检与整改', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'retail',
            'app' => ['name' => '门店巡检'],
            'modules' => [['key' => 'inspect', 'name' => '巡检']],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '门店巡检'],
            'columns' => [
                ['key' => 'grp_inspect', 'name' => '巡检', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_check', 'name' => '巡检记录', 'node_type' => 'form', 'parent_key' => 'grp_inspect', 'order' => 2],
                ['key' => 'frm_fix', 'name' => '整改单', 'node_type' => 'flow_form', 'parent_key' => 'grp_inspect', 'order' => 3],
            ],
        ]), 42);

        return $session->refresh();
    }
}

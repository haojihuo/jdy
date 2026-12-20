<?php

namespace Tests\Unit\Xiaobai;

use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Requirements\RequirementParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 小白的说法：兜底抽取、方案卡上的「同意 / 放弃」、指代不清时先猜再确认、建系统时「就两张表」。
 * 都不调真模型；要模型的地方用假模型。
 */
class XiaobaiSayingsTest extends TestCase
{
    // ---------- 兜底抽取：业务话也要抽得出改动类型 ----------

    /** @return array<string, array{0: list<string>, 1: string, 2: array<string, mixed>|null}> */
    public static function hardRequirements(): array
    {
        $s1 = ['现场照片', '整改照片', '门店', '状态', '检查结果', '问题描述'];
        $s2 = ['申请人', '请假类型', '开始时间', '请假事由'];
        $s8 = ['姓名', '联系电话', '简历附件', '来源渠道', '候选人状态', '面试评价'];
        $s9 = ['合同名称', '对方单位', '合同附件', '到期日期'];

        return [
            '只能选 → 选择' => [$s2, '请假那个类型让他们选，别自己打字', ['field' => '请假类型', 'control' => 'select']],
            '固定那几种 → 选择' => [$s1, '状态要固定那几种', ['field' => '状态', 'control' => 'select']],
            '就那几个渠道 → 选择' => [$s8, '来源就那几个渠道', ['field' => '来源', 'control' => 'select']],
            '别让他们手打 → 选择' => [$s1, '巡检的时候店名别让他们手打了', ['field' => '店名', 'control' => 'select']],
            '附件必须传 → 唯一的附件项必填' => [$s9, '附件必须传', ['field' => '合同附件', 'required' => true]],
            '写很多字 → 多行' => [$s8, '不对不对，评价那个要能写很多字', ['field' => '评价', 'control' => 'textarea']],
            '太长了填不完 → 多行' => [$s2, '事由那个太长了填不完', ['field' => '事由', 'control' => 'textarea']],
            '谁提的就是谁 → 默认当前人' => [$s2, '申请人不用填了，谁提的就是谁', ['field' => '申请人', 'default' => '@me']],
            '默认今天' => [$s2, '开始时间默认今天', ['field' => '开始时间', 'default' => '@now']],
            '候选人不是选人' => [$s8, '候选人重复的要提示一下', null],
        ];
    }

    #[DataProvider('hardRequirements')]
    public function test_business_words_become_hard_requirements(array $known, string $text, ?array $want): void
    {
        $items = (new RequirementParser([], $known))->parse($text)['items'];

        if ($want === null) {
            $this->assertSame([], array_filter($items, static fn (array $i): bool => in_array($i['control'], ['member', 'member_multi'], true)), $text);

            return;
        }

        $this->assertNotEmpty($items, $text);
        foreach ($want as $key => $value) {
            $this->assertSame($value, $items[0][$key], $text.' · '.$key);
        }
    }

    /** 「拍照那个要必须拍」而两张单都有照片：抽到「图片 + 必填」，但不替模型拍板是哪一项，留给修改那一步先猜再确认 */
    public function test_must_shoot_with_two_photo_fields_is_kept_for_the_guess(): void
    {
        $r = (new RequirementParser([], ['现场照片', '整改照片']))->parse('拍照那个要必须拍');

        $this->assertSame([], $r['items']);
        $this->assertSame('image', $r['unbound'][0]['control'] ?? null);
        $this->assertTrue($r['unbound'][0]['required'] ?? null);

        // 只有一个照片项时就是它
        $one = (new RequirementParser([], ['发票照片', '金额']))->parse('拍照那个必须拍');
        $this->assertSame('发票照片', $one['items'][0]['field'] ?? null);
        $this->assertTrue($one['items'][0]['required']);
    }

    // ---------- 规则：问句和要求、「提前」、句子长 ----------

    #[DataProvider('askOrTell')]
    public function test_question_or_request(string $text, string $kind): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));

        $this->assertSame($kind, $router->byRules(['instruction' => $text, 'selection' => []])->kind, $text);
    }

    public static function askOrTell(): array
    {
        return [
            ['能不能让他们只能选不能乱写', Intent::QUICK_EDIT],
            ['可不可以自动算天数', Intent::QUICK_EDIT],
            ['天数能不能自己算出来，他们老算错', Intent::QUICK_EDIT],
            ['简历那个能直接传吗', Intent::QUESTION],
            ['能把金额改成必填吗', Intent::QUICK_EDIT],
            ['发布后数据会丢吗', Intent::QUESTION],
            ['商品太多了一个个加太累，能一次导进去吗', Intent::QUESTION],
            ['这个字段是干嘛的', Intent::QUESTION],
            ['每个月看看各部门花了多少', Intent::QUICK_EDIT],
            // 「提前」是提醒，不是挪位置；说法照样认成要改（平台暂时做不到，由修改那一步如实说）
            ['合同快到期了提前一个月告诉我', Intent::QUICK_EDIT],
            // 长句、带「流程 / 关联 / 负责人」不再一律出方案
            ['改一下流程，我要的是先分派后整改，整改完了区域经理还要复查一下，没弄好打回去重弄', Intent::QUICK_EDIT],
            ['客户名称别手打了，关联到客户档案里去选，负责人默认是我', Intent::QUICK_EDIT],
            // 真正的大调整仍然出方案
            ['客户投诉也要管起来', Intent::PROPOSAL],
            ['我们企业还会有过程控制人', Intent::PROPOSAL],
        ];
    }

    public function test_reminder_is_not_a_move(): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));
        $intent = $router->byRules(['instruction' => '合同快到期了提前一个月告诉我', 'selection' => []]);

        $this->assertStringContainsString('remind', $intent->reason);
        $this->assertStringNotContainsString('move', $intent->reason);
        $this->assertLessThan(0.9, $intent->confidence, '平台暂时做不到的，要让模型看一眼再说');
    }

    // ---------- 先猜再确认 ----------

    public function test_short_vague_words_guess_from_context_instead_of_asking_to_click(): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));
        $context = [
            'selection' => [],
            'columns_text' => "- grp：门店 [group]\n  - frm_a：巡检记录 [form]\n  - frm_b：整改单 [flow_form]",
            'history_text' => "用户：拍照那个要必须拍\nAI：好，整改单的「整改照片」以后不拍就交不了。",
        ];

        foreach (['还是不对', '不好用', '太乱了', '重新弄一下', '就按别人家那样弄', '员工说看不懂'] as $text) {
            $intent = $router->byRules(['instruction' => $text] + $context);
            $this->assertSame(Intent::CLARIFY, $intent->kind, $text);
            $this->assertFalse(IntentRouter::technicalAsk($intent->reply), $text.' → '.$intent->reply);
            $this->assertStringContainsString('可以吗', $intent->reply, $text.'：要带推荐改法请他点头');
        }

        $this->assertStringContainsString('整改照片', $router->byRules(['instruction' => '还是不对'] + $context)->reply, '上一轮刚改的那一项');
        $this->assertStringContainsString('巡检记录', $router->byRules(['instruction' => '不好用'] + $context)->reply);
    }

    /** 模型反问里带「表单、字段」时换成先猜的那句；话里已有明确改法时不空问，交给修改那一步 */
    public function test_model_asks_are_turned_into_guesses(): void
    {
        $context = ['selection' => [], 'selection_text' => '', 'columns_text' => "- frm_a：巡检记录 [form]\n- frm_b：整改单 [flow_form]", 'history_text' => ''];
        $session = new \App\Models\AiGenSession(['id' => 1]);

        $client = (new FakeDeepSeekClient)->pushJson(['intent' => 'clarify_needed', 'confidence' => 0.6, 'reply' => '您是指哪个表单上的哪些字段要改成只能从选项里选？']);
        $intent = (new IntentRouter($client, $this->createMock(SessionService::class)))->route($session, ['instruction' => '能不能让他们只能选不能乱写'] + $context);
        $this->assertSame(Intent::QUICK_EDIT, $intent->kind);

        $client = (new FakeDeepSeekClient)->pushJson(['intent' => 'clarify_needed', 'confidence' => 0.6, 'reply' => '具体是哪张表单、哪个字段？']);
        $intent = (new IntentRouter($client, $this->createMock(SessionService::class)))->route($session, ['instruction' => '不好用'] + $context);
        $this->assertSame(Intent::CLARIFY, $intent->kind);
        $this->assertFalse(IntentRouter::technicalAsk($intent->reply), $intent->reply);

        // 模型自己先猜了、说的是业务话：原样用
        $client = (new FakeDeepSeekClient)->pushJson(['intent' => 'clarify_needed', 'confidence' => 0.6, 'reply' => '是觉得巡检要填的太多吧？我建议把备注改成可以不填，可以吗？']);
        $intent = (new IntentRouter($client, $this->createMock(SessionService::class)))->route($session, ['instruction' => '不好用'] + $context);
        $this->assertSame('是觉得巡检要填的太多吧？我建议把备注改成可以不填，可以吗？', $intent->reply);
    }

    /** 我们先猜、问「可以吗」，他回「可以」：按推荐的改法直接改，不再问一遍 */
    public function test_yes_to_our_guess_goes_straight_to_the_edit(): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));
        $history = "用户：不好用\nAI：我猜是「巡检记录」要填的东西太多。我建议不常用的项改成可以不填。先按这个改，可以吗？\n用户：可以";

        foreach (['可以', '对，改吧', '行'] as $yes) {
            $intent = $router->byRules(['instruction' => $yes, 'selection' => [], 'history_text' => str_replace('用户：可以', '用户：'.$yes, $history)]);
            $this->assertSame(Intent::QUICK_EDIT, $intent->kind, $yes);
            $this->assertGreaterThanOrEqual(0.9, $intent->confidence);
        }

        // 上一句 AI 没在问，单说「可以」不算
        $this->assertNotSame(Intent::QUICK_EDIT, $router->byRules(['instruction' => '可以', 'selection' => [], 'history_text' => 'AI：已经改好了。'])->kind);
    }

    public function test_okay_without_a_card_is_just_acknowledged(): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));
        $intent = $router->byRules(['instruction' => '行吧先这样', 'selection' => []]);

        $this->assertSame(Intent::ACK, $intent->kind);
        $this->assertGreaterThanOrEqual(0.9, $intent->confidence, '不为一句「行吧」花一次模型调用');
    }

    // ---------- 方案卡还在时的「同意 / 放弃」 ----------

    #[DataProvider('answers')]
    public function test_answers_to_a_pending_proposal(string $text, ?string $verdict, string $rest = ''): void
    {
        $this->assertSame(['verdict' => $verdict, 'rest' => $rest], ChatService::answerToProposal($text), $text);
    }

    public static function answers(): array
    {
        return [
            ['同意', 'accept'], ['可以', 'accept'], ['行', 'accept'], ['好的', 'accept'], ['可以，就这样', 'accept'],
            ['行吧先这样', 'accept'], ['行吧，先这样吧。', 'accept'], ['不是说行了吗，你直接弄啊', 'accept'], ['可以就这么办吧', 'accept'],
            ['就按你说的来', 'accept'], ['没问题，开始吧', 'accept'], ['那就这样', 'accept'],
            ['可以就这么办吧，另外整改完了要有人去复查，没弄好打回去重弄', 'accept', '整改完了要有人去复查，没弄好打回去重弄'],
            ['行，还有发票那个必须传', 'accept', '发票那个必须传'],
            // 都行 / 你看着办 / 随便 / 都好 / 你看着来 / 听你的：没主意时的点头也算同意
            ['都行', 'accept'], ['你看着办', 'accept'], ['随便', 'accept'], ['都好', 'accept'], ['你看着来吧', 'accept'], ['听你的', 'accept'],
            ['随便吧，你看着办', 'accept'], ['确定', 'accept'],
            ['都行，另外整改单改叫整改复查单', 'accept', '整改单改叫整改复查单'],
            ['你看着办吧，还有发票那个必须传', 'accept', '发票那个必须传'],
            ['不撤了', 'reject'],
            // 带了具体内容的不算点头
            ['随便填几个选项', null], ['听你的，但是金额要必填', null],
            ['算了', 'reject'], ['不要了', 'reject'], ['算了吧', 'reject'], ['那就算了', 'reject'], ['先不改了', 'reject'],
            // 这些是对方案的意见，不是表态
            ['行政部也要审批', null], ['可以再加一张表', null], ['取消必填', null], ['行，但是审批要改成两级', null], ['不要单独建表，放到工单里就行', null],
        ];
    }

    // ---------- 建系统：「就两张表」 ----------

    public function test_only_the_named_modules_are_ticked(): void
    {
        $modules = array_map(static fn (string $n): array => ['key' => $n, 'name' => $n, 'recommended' => true, 'selected' => true], ['门店档案', '巡检计划', '巡检记录', '整改单', '检查项标准']);
        $intent = '我们有十几家门店，督导每周去店里巡检，查出问题就让店长整改，整改完拍照，区域经理要审核一下。就两张表：巡检记录和整改单。';

        $out = ClarifyService::onlyWhatTheyNamed($modules, $intent);

        $this->assertSame(['巡检记录', '整改单'], array_values(array_column(array_filter($out, static fn (array $m): bool => $m['selected']), 'name')));
        $this->assertCount(5, $out, '其余的照样列出来，他想要可以自己勾');

        // 没点名字：按推荐顺序只勾前两个
        $out = ClarifyService::onlyWhatTheyNamed($modules, '做个设备管理，两张表就够了');
        $this->assertSame(2, count(array_filter($out, static fn (array $m): bool => $m['selected'])));

        // 没限定：原样
        $this->assertSame($modules, ClarifyService::onlyWhatTheyNamed($modules, '做一套门店巡检系统'));
    }
}

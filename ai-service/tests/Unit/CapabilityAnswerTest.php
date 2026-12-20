<?php

namespace Tests\Unit;

use App\Domain\Expert\PlainReply;
use App\Domain\Expert\PlatformFacts;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\CapabilityAnswer;
use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\SessionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 「能不能做 X」的回答（狠测 P10：「业主能不能自己扫个码就报修？超过一天没人派的单子给我发个短信提醒」直接失败、一个字没答）。
 */
class CapabilityAnswerTest extends TestCase
{
    public const B1 = '业主能不能自己扫个码就报修 不用打电话？还有超过一天没人派的单子 给我发个短信提醒';

    /** @return array<string, array{string, bool}> */
    public static function questions(): array
    {
        return [
            'B1 扫码 + 短信' => [self::B1, true],
            '短信提醒吗' => ['超过一天没人派的单子能发短信提醒吗', true],
            '定时统计' => ['每个月能自动统计一下哪个店问题最多吗', true],
            '按角色看' => ['能不能按角色看到不同的数据？', true],
            '自动派单' => ['报修进来能自动派给对应小区的师傅吗', true],
            '扫码怎么弄' => ['员工扫码填巡检怎么弄', true],
            // 客气的要求，照常去改
            '可不可以自动算' => ['可不可以自动算天数', false],
            '能不能只能选' => ['能不能让他们只能选不能乱写', false],
            '提前告诉我' => ['合同快到期了提前一个月告诉我', false],
            '改结构顺带问' => ['能把金额改成必填吗，到期了提醒我', false],
            // 问的不是平台能力
            '排名能做吗' => ['每个店的排名能做吗', false],
            '派单与完工能改名吗' => ['派单与完工那张能改名吗', false],
            'M4a 问系统现状' => ['那师傅收到以后 能在上面填完工时间 修了啥 用了啥料吗？', false],
            '撤回' => ['撤回', false],
        ];
    }

    #[DataProvider('questions')]
    public function test_capability_questions_are_recognised(string $text, bool $expected): void
    {
        $this->assertSame($expected, CapabilityAnswer::isQuestion($text, $this->repairSystem()), $text);
    }

    /** 规则直接判成提问，不交给模型分类，也就不会再被判成出方案 */
    public function test_router_sends_b1_to_question_without_asking_the_model(): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));
        $intent = $router->byRules(['instruction' => self::B1, 'selection' => [], 'known_names' => ['报修单', '派单与完工', '派单时间']]);

        $this->assertSame(Intent::QUESTION, $intent->kind);
        $this->assertSame(IntentRouter::CAPABILITY_QUESTION, $intent->reason);
        $this->assertGreaterThanOrEqual(0.9, $intent->confidence);
    }

    public function test_b1_answer_says_what_works_what_does_not_and_where(): void
    {
        $reply = CapabilityAnswer::reply(self::B1, $this->repairSystem());

        // 扫码：业主没账号填不了，问卷能免登录但不进系统；员工用入口码
        $this->assertStringContainsString('问卷管理', $reply);
        $this->assertStringContainsString('不会自动进这套系统', $reply);
        $this->assertStringContainsString('二维码设置', $reply);
        $this->assertStringContainsString('「报修单」', $reply);
        // 短信：做不到，给替代
        $this->assertMatchesRegularExpression('/短信：做不到/u', $reply);
        $this->assertStringContainsString('服务号', $reply);
        // 提醒：在哪配，而且说清楚不看有没有人派
        $this->assertStringContainsString('消息推送设置', $reply);
        $this->assertStringContainsString('表单日期提醒', $reply);
        $this->assertStringContainsString('不会看单子有没有人派', $reply);
        // 不说已经配好了，不出技术词
        $this->assertFalse(CapabilityAnswer::claimsDone($reply));
        $this->assertDoesNotMatchRegularExpression('/[a-z]+_[a-z]+|ops?\b|字段编号/u', $reply);
    }

    /** 回答里「」括起来的入口名都是界面上真有的（资料库菜单 / 按钮名、PlainReply::UI_NAMES、这套系统里的名字） */
    public function test_entry_names_in_answers_are_real(): void
    {
        $bp = $this->repairSystem();
        $real = array_flip([...PlatformFacts::uiNames(), ...PlainReply::UI_NAMES, '基础设置', '二维码设置', '消息推送设置', '报修单', '派单与完工']);
        // 举例的说法，不是入口
        $examples = ['金额 = 数量 × 单价', '复查那一步看不到费用', '11 位手机号', '添加并管理本人数据', '添加并管理本部门数据', '添加并管理全部数据', '不能重复', '谁被选中就派给谁'];
        $texts = [
            self::B1,
            '每个月能自动统计一下哪个店问题最多吗',
            '能不能按角色看到不同的数据？',
            '报修进来能自动派给对应小区的师傅吗',
            '整改费用能别让店员看到吗',
            '总价能自动算吗',
            '同一天不能重复录，能做到吗',
            '手机号填错了能拦住吗',
            '员工扫码填报修单怎么弄',
        ];

        foreach ($texts as $text) {
            $reply = CapabilityAnswer::reply($text, $bp);
            $this->assertNotSame('', $reply, $text);
            preg_match_all('/「([^」]+)」/u', $reply, $m);

            foreach ($m[1] as $quoted) {
                if (in_array($quoted, $examples, true)) {
                    continue;
                }
                foreach (preg_split('/\s*→\s*/u', $quoted) ?: [] as $part) {
                    $this->assertArrayHasKey($part, $real, $text.' 里的「'.$quoted.'」不是界面上的名字');
                }
            }
        }
    }

    /** 对话里就能改的只有一样：结尾问「可以吗？」，他回「可以」就按这个改（IntentRouter::ourGuess） */
    public function test_doable_here_ends_with_an_offer(): void
    {
        $reply = CapabilityAnswer::reply('每个月能自动统计一下哪个店问题最多吗', $this->repairSystem());

        $this->assertStringContainsString('统计报表', $reply);
        $this->assertMatchesRegularExpression('/可以吗？$/u', $reply);
        $this->assertSame(Intent::QUICK_EDIT, (new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class)))
            ->byRules(['instruction' => '可以', 'selection' => [], 'history_text' => "用户：每个月能自动统计一下哪个店问题最多吗\nAI：".$reply."\n用户：可以"])->kind);
    }

    public function test_no_capability_no_answer(): void
    {
        $this->assertSame('', CapabilityAnswer::reply('派单与完工那张能改名吗', $this->repairSystem()));
    }

    /** 改动那一步失败后兜底：先说系统没变 */
    public function test_failed_edit_answer_says_nothing_changed(): void
    {
        $this->assertStringStartsWith('这次没改成，系统里没有任何改动。', CapabilityAnswer::reply(self::B1, $this->repairSystem(), true));
    }

    /** 狠测 P6：回答问题时把单子现在的样子给模型（有用料明细、师傅那一步能填什么） */
    public function test_system_facts_list_subform_rows_and_step_fields(): void
    {
        $facts = CapabilityAnswer::systemFacts($this->repairSystem(), '那师傅收到以后 能在派单那张上面填完工时间 用了啥料吗？');

        $this->assertStringContainsString('「派单与完工」', $facts);
        $this->assertStringContainsString('明细「用料明细」（每行填：材料名称、数量）', $facts);
        $this->assertStringContainsString('维修师傅处理', $facts);
        $this->assertStringContainsString('这一步能填：完工时间', $facts);
    }

    public function test_claims_done(): void
    {
        $this->assertTrue(CapabilityAnswer::claimsDone('已经帮您配好了短信提醒'));
        $this->assertTrue(CapabilityAnswer::claimsDone('扫码报修已加好了'));
        $this->assertFalse(CapabilityAnswer::claimsDone('发布时已默认每人只看自己录的'));
    }

    private function repairSystem(): Blueprint
    {
        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $order = $norm([
            ['key' => 'owner', 'label' => '业主姓名', 'type' => 'input_text'],
            ['key' => 'desc', 'label' => '报修内容', 'type' => 'textarea'],
        ]);
        $dispatch = $norm([
            ['key' => 'time', 'label' => '派单时间', 'type' => 'date_time'],
            ['key' => 'worker', 'label' => '维修师傅', 'type' => 'member_picker'],
            ['key' => 'done', 'label' => '完工时间', 'type' => 'date_time'],
            ['key' => 'items', 'label' => '用料明细', 'type' => 'subform', 'children' => [
                ['key' => 'mat', 'label' => '材料名称', 'type' => 'input_text'],
                ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ]],
        ]);
        $done = array_values(array_filter($dispatch, static fn (array $f): bool => $f['label'] === '完工时间'))[0];

        return Blueprint::fromArray([
            'app' => ['name' => '物业报修管理'],
            'columns' => [
                ['key' => 'grp', 'name' => '报修', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_order', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp'],
                ['key' => 'frm_dispatch', 'name' => '派单与完工', 'node_type' => 'flow_form', 'parent_key' => 'grp'],
            ],
        ])->with('forms', [
            'frm_order' => FormDocumentFactory::make('报修单', $order),
            'frm_dispatch' => FormDocumentFactory::make('派单与完工', $dispatch),
        ])->with('approval_flows', [[
            '__columnKey' => 'frm_dispatch', 'form_name' => '派单与完工', 'pattern_code' => 'one_level', 'params' => [],
            'flow' => ['nodes' => [['id' => 'appr_1', 'type' => 'approval', 'name' => '维修师傅处理',
                'approver' => ['mode' => 'memberField', 'memberFieldLabel' => '维修师傅'],
                'fields' => [['fieldId' => $done['id'], 'visibility' => 'editable']]]], 'settings' => []],
        ]]);
    }
}

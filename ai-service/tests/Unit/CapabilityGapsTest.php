<?php

namespace Tests\Unit;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ExecutionReport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 「要平台能力」的认法：正例、反例都用狠测原话（product/cube-ai-design/狠测报告-20261217.md，会话 36 物业报修、会话 33 门店巡检）。
 *
 * 狠测 P3：只要原话或方案里有「派单」两个字就附「自动派单做不到…不能算改好了」，改对了也说没改好。
 * 标准：只有客户要系统自己去做某件事时才算；单据名、填写项名、选项、已有内容里的词不算；否定的不算。
 */
class CapabilityGapsTest extends TestCase
{
    /** @return array<string, array{string, string}> 原话 => 应该认出的能力 */
    public static function asks(): array
    {
        return [
            // 自动派单：要系统自己分派
            '夜间自动分' => ['晚上的单子自动分给值班的人', CapabilityGaps::DISPATCH],
            '按小区自动派' => ['报修进来按小区自动派给对应的师傅', CapabilityGaps::DISPATCH],
            '轮流接单' => ['师傅轮流接单，一人一单', CapabilityGaps::DISPATCH],
            '没人接系统派' => ['超过半小时没人接的单子系统自动派给组长', CapabilityGaps::DISPATCH],
            // 提醒、短信（会话 36 B1）
            'B1 短信提醒' => ['还有超过一天没人派的单子 给我发个短信提醒', CapabilityGaps::REMINDER],
            'B1 短信' => ['还有超过一天没人派的单子 给我发个短信提醒', CapabilityGaps::SMS],
            '提前一天' => ['整改快到期了提前一天告诉我', CapabilityGaps::REMINDER],
            '超时通知' => ['超过两天没处理的通知一下我', CapabilityGaps::REMINDER],
            // 扫码（会话 36 B1）
            'B1 扫码' => ['业主能不能自己扫个码就报修 不用打电话？', CapabilityGaps::SCAN],
            '扫码填巡检' => ['在店里扫码填巡检', CapabilityGaps::SCAN],
            // 定时统计：只有「每月自动 / 定时发给我」才算（排名本身 D1 起对话里能加，见反例）
            '每月统计' => ['每个月自动统计一下哪个店问题最多', CapabilityGaps::SCHEDULED_STATS],
            '月底自动发排行' => ['每个月底自动把门店问题排行发给我', CapabilityGaps::SCHEDULED_STATS],
            '定时发老板' => ['定时把报修统计发给老板', CapabilityGaps::SCHEDULED_STATS],
            '月底发给我' => ['月底发给我一份各店问题数', CapabilityGaps::SCHEDULED_STATS],
            '排名自动推送' => ['小区排名自动推送到我微信', CapabilityGaps::SCHEDULED_STATS],
            // 谁能看哪些数据
            '只看自己店' => ['店长只能看到自己店的单子', CapabilityGaps::VISIBILITY],
            '按角色' => ['能不能按角色看到不同的数据', CapabilityGaps::VISIBILITY],
            // 某一项不让某些人看
            '别让店员看' => ['整改费用别让店员看到', CapabilityGaps::FIELD_VISIBILITY],
            '师傅看不到' => ['师傅看不到费用就行', CapabilityGaps::FIELD_VISIBILITY],
            // 自动算（会话 36 M5）
            'M5 自动算' => ['还有派单那张加个人工费，总共多少钱要自动算出来 用料加人工', CapabilityGaps::FORMULA],
            'M6a 自动乘' => ['之前那个金额不是能自动乘出来吗 怎么这个就不行', CapabilityGaps::FORMULA],
            '不能重复' => ['同一个店同一天不能重复录巡检', CapabilityGaps::UNIQUE],
            '格式校验' => ['手机号填错了要提示', CapabilityGaps::VALIDATE],
        ];
    }

    #[DataProvider('asks')]
    public function test_real_requests_are_recognised(string $said, string $kind): void
    {
        $this->assertContains($kind, CapabilityGaps::requested($said), $said);
    }

    /** @return array<string, array{string, string}> 原话 => 不该认出的能力 */
    public static function doesNotAsk(): array
    {
        return [
            // 狠测 P3：会话 36 里带「派单」、却从没要过自动派单的原话
            'M1a' => ['报修单上怎么也有派单时间 师傅 完工啥的，前台接电话的时候哪知道这些，弄掉', CapabilityGaps::DISPATCH],
            'M1b' => ['状态那个留着吧 我要看哪些单子还没派，其他删', CapabilityGaps::DISPATCH],
            'M2a' => ['派单那张 师傅那个别是死的名字，师傅会换人的，改成能直接选我们公司的人，派给谁谁手机上就能看到这单', CapabilityGaps::DISPATCH],
            'M2b' => ['没做对是啥意思？？就是派单与完工里面 维修师傅 那一栏，改成选人', CapabilityGaps::DISPATCH],
            'M3a' => ['那就按你说的那个弄，单子派给哪个师傅就跑到哪个师傅那，他修完了自己填完工', CapabilityGaps::DISPATCH],
            'M3b' => ['又没做对。。你自己刚说能做的。派单那张要走个流程：前台派了，师傅那边处理', CapabilityGaps::DISPATCH],
            'M3c' => ['不对啊 怎么跑到领导那去了，是派给哪个师傅就到哪个师傅那', CapabilityGaps::DISPATCH],
            'M5' => ['回访记录改叫业主回访，那个满意度得分看不懂删了吧。还有派单那张加个人工费，总共多少钱要自动算出来 用料加人工', CapabilityGaps::DISPATCH],
            'M6c' => ['我哪知道啥编号。。就派单与完工里最下面那个总费用，让它能填', CapabilityGaps::DISPATCH],
            'M7' => ['派单与完工这张单子太长了，拆开吧，派单归派单 完工归完工', CapabilityGaps::DISPATCH],
            '建2' => ['楼栋那些不用弄 业主档案也先不要，太麻烦。就报修、派单、回访，完工那个跟派单放一起吧', CapabilityGaps::DISPATCH],
            // 抱怨「看不到」不是要隐藏
            'M6a 我看不到' => ['那总费用现在是谁填？我看是灰的填不了啊', CapabilityGaps::FIELD_VISIBILITY],
            '我看不到那一栏' => ['我看不到总费用那一栏了', CapabilityGaps::FIELD_VISIBILITY],
            // 否定的不算
            '不用提醒' => ['到期了也不用提醒，我自己会看', CapabilityGaps::REMINDER],
            '不要排名' => ['不要排名了，太麻烦', CapabilityGaps::SCHEDULED_STATS],
            '别自动算' => ['金额别自动算，手填就行', CapabilityGaps::FORMULA],
            // 排名、按某一项统计：D1 起有通用排名报表（rank_count / rank_amount），对话里能做，不是缺口（会话 33 R3、会话 36 B3）
            'R3 排名' => ['老板说要能看到每个店的排名', CapabilityGaps::SCHEDULED_STATS],
            'B3 小区排名' => ['老板说要能看到每个小区的排名，哪个小区报修最多 修得最慢', CapabilityGaps::SCHEDULED_STATS],
            'R4 按问题多的排' => ['行 就按问题多的排 你弄吧', CapabilityGaps::SCHEDULED_STATS],
            '排行榜' => ['给我出个门店问题排行榜', CapabilityGaps::SCHEDULED_STATS],
            '每天自动带日期' => ['巡检日期每天自动带出今天', CapabilityGaps::SCHEDULED_STATS],
            // 「统计」两个字不等于要定时统计
            '改报表名' => ['报修单统计那张的名字改成报修汇总', CapabilityGaps::SCHEDULED_STATS],
            '短信验证码' => ['短信验证码那一项删了', CapabilityGaps::SMS],
            '重复报修' => ['返修就是重复报修的单子，在原来那张单上记', CapabilityGaps::UNIQUE],
        ];
    }

    #[DataProvider('doesNotAsk')]
    public function test_business_words_and_complaints_are_not_capability_requests(string $said, string $kind): void
    {
        $this->assertNotContains($kind, CapabilityGaps::requested($said), $said);
    }

    /** 系统里已有的名字（单据、填写项、选项、步骤、报表）先抹掉：「到期提醒日期」这一项、「排名」这个报表不是在要能力 */
    public function test_existing_names_do_not_count(): void
    {
        $bp = $this->repairSystem();
        $names = CapabilityGaps::names($bp);

        $this->assertContains('派单与完工', $names);
        $this->assertContains('用料明细', $names);
        $this->assertContains('材料名称', $names);
        $this->assertContains('已提醒业主', $names);
        $this->assertContains('维修师傅处理', $names);
        $this->assertContains('自动派单记录', $names);

        $this->assertSame([], CapabilityGaps::requested('回访提醒日期那一项删掉', $names));
        $this->assertSame([], CapabilityGaps::requested('把选项「已提醒业主」去掉', $names));
        $this->assertSame([], CapabilityGaps::requested('小区报修排名那张报表改个名', $names));
        $this->assertSame([], CapabilityGaps::requested('自动派单记录那一项删了吧', $names));
        // 抹掉名字后，真要的能力照样认
        $this->assertSame([CapabilityGaps::REMINDER], CapabilityGaps::requested('回访提醒日期快到了提前一天提醒我', $names));
    }

    /** 狠测 P3 / M2b：改对了（维修师傅改成选人），方案里带「派单」，回复不再附「自动派单做不到」，对账也没有没对上的 */
    public function test_correct_change_on_the_dispatch_form_is_not_flagged(): void
    {
        $before = $this->repairSystem();
        $after = $this->withFieldType($before, 'frm_dispatch', '维修师傅', 'member_picker');
        $diff = ChangeDiff::between($before, $after);
        $this->assertFalse($diff->isEmpty());

        $request = "没做对是啥意思？？就是派单与完工里面 维修师傅 那一栏，改成选人\n把「派单与完工」的「维修师傅」改成选公司里的人，派单时直接选";
        $r = ExecutionReport::build($before, $after, $diff, $request, [['title' => '维修师傅改成选人', 'detail' => '派单与完工里的维修师傅改成成员单选']]);

        $this->assertStringNotContainsString('自动派单', $r['reply']);
        $this->assertSame([], $r['audit']['unmet']);
    }

    /** 真要自动派单、这次也没改处理人：照实说，并给替代办法 */
    public function test_real_auto_dispatch_request_is_still_reported(): void
    {
        $before = $this->repairSystem();
        $after = $this->withFieldType($before, 'frm_dispatch', '维修师傅', 'member_picker');

        $gaps = CapabilityGaps::unmet('报修进来按小区自动派给对应的师傅', ChangeDiff::between($before, $after), $after);

        $this->assertSame([CapabilityGaps::DISPATCH], array_column($gaps, 'kind'));
        $this->assertStringContainsString('单子上填的处理人', $gaps[0]['text']);
    }

    /** 改了审批处理人（谁被选中就派给谁）：对话里能做的已经做了，不再说一遍做不到 */
    public function test_dispatch_counts_as_done_when_the_approver_was_changed(): void
    {
        $before = $this->repairSystem();
        $after = Blueprint::fromArray(array_replace_recursive($before->toArray(), ['approval_flows' => [0 => ['flow' => ['nodes' => [0 => ['approver' => ['mode' => 'memberField', 'memberFieldLabel' => '维修师傅']]]]]]]));
        $diff = ChangeDiff::between($before, $after);
        $this->assertContains('node_approver', array_column($diff->items, 'kind'));

        $this->assertSame([], CapabilityGaps::unmet('单子自动派给小区对应的师傅', $diff, $after));
    }

    /** 「每月自动统计」：加了报表就算做到；还要「发给我」时报表推送不了，照实说并给替代 */
    public function test_scheduled_stats_is_met_by_a_report_unless_a_push_is_wanted(): void
    {
        $before = $this->repairSystem();
        $after = Blueprint::fromArray(array_replace($before->toArray(), ['data_flows' => [...$before->dataFlows(), ['name' => '小区报修数', 'pattern_code' => 'rank_count__b2', 'source' => 'frm_order']]]));
        $diff = ChangeDiff::between($before, $after);
        $this->assertContains('data_flow_added', array_column($diff->items, 'kind'));

        $this->assertSame([], CapabilityGaps::unmet('每个月自动统计一下哪个小区报修最多', $diff, $after));

        $gaps = CapabilityGaps::unmet('每个月底自动把小区报修排行发给我', $diff, $after);
        $this->assertSame([CapabilityGaps::SCHEDULED_STATS], array_column($gaps, 'kind'));
        $this->assertStringContainsString('做不到定时把结果发给谁', $gaps[0]['text']);
        $this->assertStringContainsString('自定义时间提醒', $gaps[0]['text']);
    }

    /** 狠测 P6：建系统时能出公式，不能再说「AI 生成的系统里设不了公式」；W3 起对话里也能设（set_formula） */
    public function test_formula_text_matches_what_the_platform_does(): void
    {
        $text = CapabilityGaps::explain(CapabilityGaps::FORMULA, $this->repairSystem());

        $this->assertStringContainsString('这次没设上公式', $text);
        $this->assertStringContainsString('对话里能设', $text);
        $this->assertStringNotContainsString('设不了公式', $text);
    }

    /** 「超过一天没人派」：日期提醒不看状态，要说清楚 */
    public function test_reminder_about_unhandled_orders_explains_the_limit(): void
    {
        $text = CapabilityGaps::explain(CapabilityGaps::REMINDER, $this->repairSystem(), '超过一天没人派的单子提醒我');

        $this->assertStringContainsString('不看单子有没有人处理', $text);
        $this->assertStringContainsString('自定义时间提醒', $text);
    }

    // ---------- 物业报修（会话 36 的样子） ----------

    private function repairSystem(): Blueprint
    {
        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $order = $norm([
            ['key' => 'owner', 'label' => '业主姓名', 'type' => 'input_text'],
            ['key' => 'desc', 'label' => '报修内容', 'type' => 'textarea'],
            ['key' => 'remind_day', 'label' => '回访提醒日期', 'type' => 'date_time'],
            ['key' => 'notice', 'label' => '通知状态', 'type' => 'select', 'options' => ['已提醒业主', '未联系']],
        ]);
        $dispatch = $norm([
            ['key' => 'time', 'label' => '派单时间', 'type' => 'date_time'],
            ['key' => 'worker', 'label' => '维修师傅', 'type' => 'select', 'options' => ['张师傅', '李师傅']],
            ['key' => 'log', 'label' => '自动派单记录', 'type' => 'textarea'],
            ['key' => 'items', 'label' => '用料明细', 'type' => 'subform', 'children' => [
                ['key' => 'mat', 'label' => '材料名称', 'type' => 'input_text'],
                ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ]],
        ]);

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
            'flow' => ['nodes' => [['id' => 'appr_1', 'type' => 'approval', 'name' => '维修师傅处理', 'approver' => ['mode' => 'deptLeader', 'deptLeaderLevel' => 1], 'fields' => []]], 'settings' => []],
        ]])->with('data_flows', [['name' => '小区报修排名', 'pattern_code' => 'rank_count__a1', 'source' => 'frm_order']]);
    }

    private function withFieldType(Blueprint $bp, string $formKey, string $label, string $type): Blueprint
    {
        $data = $bp->toArray();

        foreach ($data['forms'][$formKey]['fieldSchema'] as $i => $field) {
            if (($field['label'] ?? '') === $label) {
                $data['forms'][$formKey]['fieldSchema'][$i]['type'] = $type;
                $data['forms'][$formKey]['fieldSchema'][$i]['specialSettings'] = [];
            }
        }

        return Blueprint::fromArray($data);
    }
}

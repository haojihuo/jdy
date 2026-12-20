<?php

namespace Tests\Unit;

use App\Domain\Generation\Modify\ChangeGuard;
use App\Domain\Generation\Turn\ClarifyReply;
use App\Domain\Requirements\ScopeLimits;
use PHPUnit\Framework\TestCase;

/**
 * 狠测报告 20261217 · P5：建系统阶段客户亲口划的范围是硬约束；追问卡下打字点头就往下走。
 * 输入都是狠测原话（会话 36 物业报修、会话 37 火锅店进货）。
 */
class ScopeLimitsTest extends TestCase
{
    private const S36_INTENT = '我们是个物业公司 管着三个小区，业主报修现在都是打电话给前台 前台拿本子记，然后派给维修师傅，修完了也没人回访，经常扯皮。想弄个系统管起来';

    private const S36_2 = '楼栋那些不用弄 业主档案也先不要，太麻烦。就报修、派单、回访，完工那个跟派单放一起吧。师傅基本是固定的 一个小区一个师傅';

    private const S36_3 = '别的都按你说的来，返修是有的，返修就在原来那张单上记 别另开';

    private const S36_4 = '怎么又问一遍。。我说了按你说的来，直接弄吧';

    private const S37_INTENT = '开了三家火锅店 哦不对现在是两家 关了一家。每天各店厨师长报要进的菜和肉，我这边汇总了跟供应商下单，到货了店里要验收 斤数不对的要扣钱。月底跟供应商对账老对不上';

    private const S37_2 = '太多了看不过来，就要报货 下单 验收扣钱 月底对账这几个，什么库存批次质量的都不要';

    private const S37_4 = '怎么搞出十几张。。客户档案 价格折扣 仓库库位 付款这些我都没说要，删掉。就留报货 下单 验收扣款 对账，再加个供应商和菜品的档案';

    // ---------- 会话 36 ----------

    public function test_property_repair_scope(): void
    {
        $scope = ScopeLimits::fromSayings([self::S36_INTENT, self::S36_2, self::S36_3]);

        $this->assertNotNull($scope->refuses('楼栋房源'));
        $this->assertNotNull($scope->refuses('业主档案'));
        $this->assertNotNull($scope->refuses('返修登记'), '「别另开」');
        $this->assertNotNull($scope->refuses('完工登记'), '「完工那个跟派单放一起」');
        $this->assertNull($scope->refuses('派单与完工'), '并在派单里的那张不算');
        $this->assertNull($scope->refuses('报修单'));
        $this->assertNull($scope->refuses('回访记录'));
        $this->assertTrue($scope->wanted('报修单'));
        $this->assertTrue($scope->wanted('派单与完工'));
        $this->assertTrue($scope->wanted('回访记录'));
    }

    public function test_property_repair_modules_on_the_card(): void
    {
        $scope = ScopeLimits::fromSayings([self::S36_INTENT, self::S36_2, self::S36_3]);
        $modules = $scope->applyToModules([
            ['key' => 'building', 'name' => '楼栋房源', 'recommended' => true],
            ['key' => 'owner', 'name' => '业主档案', 'recommended' => true],
            ['key' => 'repair', 'name' => '报修受理', 'recommended' => true],
            ['key' => 'dispatch', 'name' => '派单与完工', 'recommended' => true],
            ['key' => 'rework', 'name' => '返修登记', 'recommended' => true],
            ['key' => 'visit', 'name' => '回访评价', 'recommended' => true],
            ['key' => 'fee', 'name' => '收费管理', 'recommended' => true],
        ]);
        $on = array_column(array_filter($modules, static fn (array $m): bool => (bool) ($m['selected'] ?? true)), 'key');

        $this->assertSame(['repair', 'dispatch', 'visit'], array_values($on));
        $this->assertStringContainsString('别另开', $modules[4]['scope_note']);
    }

    public function test_property_repair_outline_drops_the_separate_rework_form(): void
    {
        $scope = ScopeLimits::fromSayings([self::S36_INTENT, self::S36_2, self::S36_3]);
        $out = $scope->trimColumns([
            ['key' => 'grp_a', 'name' => '报修', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_repair', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp_a'],
            ['key' => 'frm_dispatch', 'name' => '派单与完工', 'node_type' => 'flow_form', 'parent_key' => 'grp_a'],
            ['key' => 'frm_rework', 'name' => '返修登记', 'node_type' => 'form', 'parent_key' => 'grp_a'],
            ['key' => 'frm_visit', 'name' => '回访记录', 'node_type' => 'form', 'parent_key' => 'grp_a'],
            ['key' => 'grp_base', 'name' => '基础资料', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_building', 'name' => '楼栋房源', 'node_type' => 'form', 'parent_key' => 'grp_base'],
        ]);

        $this->assertSame(['报修', '报修单', '派单与完工', '回访记录'], array_column($out['columns'], 'name'), '空了的「基础资料」分组一起去掉');
        $this->assertSame(['返修登记', '楼栋房源'], array_column($out['dropped'], 'name'));
        $this->assertStringContainsString('没有建', ScopeLimits::droppedText($out['dropped']));
    }

    // ---------- 会话 37 ----------

    public function test_hotpot_purchase_keeps_only_what_was_asked(): void
    {
        $scope = ScopeLimits::fromSayings([self::S37_INTENT, self::S37_2]);
        $forms = ['门店报货单', '采购订单', '到货验收单', '验收扣款单', '供应商对账单', '供应商档案', '客户档案', '价格与折扣策略', '仓库与库位', '组织与工厂', '库存台账', '批次追溯', '质量检验单'];
        $out = $scope->trimColumns(array_map(static fn (string $n, int $i): array => ['key' => 'f'.$i, 'name' => $n, 'node_type' => 'form', 'parent_key' => null], $forms, array_keys($forms)));
        $kept = array_column($out['columns'], 'name');

        $this->assertSame(['门店报货单', '采购订单', '到货验收单', '验收扣款单', '供应商对账单', '供应商档案'], $kept, '「组织与工厂」这类没提过的不建；供应商他提过');
        $this->assertNotNull($scope->refuses('库存台账'));
        $this->assertNotNull($scope->refuses('批次追溯'));
        $this->assertNotNull($scope->refuses('质量检验单'));
    }

    public function test_hotpot_second_round_names_and_additions(): void
    {
        $scope = ScopeLimits::fromSayings([self::S37_INTENT, self::S37_2, self::S37_4]);

        foreach (['客户档案', '价格与折扣策略', '仓库与库位', '付款登记'] as $name) {
            $this->assertNotNull($scope->refuses($name), $name);
        }
        $this->assertTrue($scope->wanted('供应商档案'));
        $this->assertTrue($scope->wanted('菜品档案'));
        $this->assertTrue($scope->wanted('物料档案'), '菜品 = 物料');
        $this->assertFalse($scope->wanted('组织与工厂'));
    }

    public function test_an_explicit_count_is_a_hard_cap(): void
    {
        $scope = ScopeLimits::fromSayings(['做个进货的系统', '就要 4 个']);
        $this->assertSame(4, $scope->count);

        $names = ['报货单', '采购订单', '验收单', '对账单', '供应商档案', '组织与工厂'];
        $out = $scope->trimColumns(array_map(static fn (string $n, int $i): array => ['key' => 'f'.$i, 'name' => $n, 'node_type' => 'form', 'parent_key' => null], $names, array_keys($names)));

        $this->assertCount(4, $out['columns']);
        $this->assertSame(['报货单', '采购订单', '验收单', '对账单'], array_column($out['columns'], 'name'));
    }

    public function test_plain_sentences_set_no_limits(): void
    {
        foreach ([self::S36_INTENT, self::S37_INTENT, '手机号不用填', '不要漏掉合同', '师傅基本是固定的 一个小区一个师傅', '就三四个人', '还要管合同'] as $said) {
            $this->assertTrue(ScopeLimits::fromSayings([$said])->isEmpty(), $said);
        }
    }

    // ---------- 追问卡下打字 ----------

    public function test_typed_agreement_on_the_clarify_card(): void
    {
        foreach (['按你说的来', '直接弄吧', '就这样', '你定', '都行', '开始吧', self::S36_4] as $said) {
            $read = ClarifyReply::read($said);
            $this->assertTrue($read['adopt'], $said);
            $this->assertSame('', $read['rest'], $said);
        }

        $read = ClarifyReply::read(self::S36_3);
        $this->assertTrue($read['adopt']);
        $this->assertStringContainsString('别另开', $read['rest'], '点头之外的要求留着并进需求');

        foreach ([self::S36_2, '还要管合同', '我要加个整改期限', '不行', '太多了看不过来'] as $said) {
            $this->assertFalse(ClarifyReply::read($said)['adopt'], $said);
        }
    }

    public function test_typed_answers_pick_the_option_they_said(): void
    {
        $questions = [
            ['key' => 'material', 'title' => '维修用的材料要记吗？', 'type' => 'single', 'options' => [
                ['key' => 'no', 'label' => '不用记', 'recommended' => true],
                ['key' => 'rows', 'label' => '要逐行登记'],
            ]],
            ['key' => 'visit', 'title' => '回访谁来做？', 'type' => 'single', 'options' => [
                ['key' => 'front', 'label' => '前台', 'recommended' => true],
                ['key' => 'leader', 'label' => '主管'],
            ]],
        ];

        $read = ClarifyReply::read('材料要逐行登记，别的按你说的来', $questions);

        $this->assertTrue($read['adopt']);
        $this->assertSame(['material' => ['rows']], $read['answers']);
    }

    // ---------- 丢失卡上的点名 ----------

    public function test_loose_naming_on_the_loss_card(): void
    {
        $said = '报修单上怎么也有派单时间 师傅 完工啥的，前台接电话的时候哪知道这些，弄掉';

        $this->assertTrue(ChangeGuard::mentionsLoosely($said, '维修师傅'));
        $this->assertTrue(ChangeGuard::mentionsLoosely($said, '完工时间'));
        $this->assertTrue(ChangeGuard::mentionsLoosely($said, '完工照片'));
        $this->assertFalse(ChangeGuard::mentionsLoosely($said, '单据状态'), '「状态」太泛，客户没点它');
        $this->assertFalse(ChangeGuard::mentionsLoosely($said, '维修费用'));

        $tables = '客户档案 价格折扣 仓库库位 付款这些我都没说要，删掉';
        foreach (['客户档案', '价格与折扣策略', '仓库与库位', '付款登记'] as $name) {
            $this->assertTrue(ChangeGuard::mentionsLoosely($tables, $name, true), $name);
        }
        $this->assertFalse(ChangeGuard::mentionsLoosely($tables, '组织与工厂', true));

        $this->assertTrue(ChangeGuard::asksToDelete('其他删'));
        $this->assertTrue(ChangeGuard::asksToDelete('弄掉'));
        $this->assertFalse(ChangeGuard::asksToDelete('不要漏掉合同'));
        $this->assertFalse(ChangeGuard::asksToDelete('状态那个留着吧'));
    }

    // ---------- 复测 D4 · N1：「就要 4 个」是 4 样业务，不是 4 张表 ----------

    private const S38_INTENT = '我们是个化工厂，安全科管着动火、受限空间、高处这些特殊作业的审批，设备每天要点检，平时巡查发现的隐患要拍照上报整改。现在全是纸的，想弄个系统管起来';

    private const S38_2 = '太多了看不过来。就要 4 个：动火作业、受限空间作业、设备点检、隐患排查，隐患整改就在隐患那张单上记 别另开。别的都按你说的来，直接弄吧';

    public function test_count_means_named_business_items_not_tables(): void
    {
        $scope = ScopeLimits::fromSayings([self::S38_INTENT, self::S38_2]);
        $this->assertSame(4, $scope->count);
        $this->assertSame(['动火作业', '受限空间作业', '设备点检', '隐患排查'], $scope->only, '冒号后面的名字不带冒号');

        $columns = [
            ['key' => 'grp_h', 'name' => '隐患排查治理', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'f1', 'name' => '隐患排查计划', 'node_type' => 'form', 'parent_key' => 'grp_h'],
            ['key' => 'f2', 'name' => '隐患排查记录', 'node_type' => 'flow_form', 'parent_key' => 'grp_h'],
            ['key' => 'f3', 'name' => '隐患登记台账', 'node_type' => 'form', 'parent_key' => 'grp_h'],
            ['key' => 'f4', 'name' => '隐患整改通知单', 'node_type' => 'flow_form', 'parent_key' => 'grp_h'],
            ['key' => 'f5', 'name' => '隐患整改验收记录', 'node_type' => 'flow_form', 'parent_key' => 'grp_h'],
            ['key' => 'grp_s', 'name' => '特殊作业许可', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'f6', 'name' => '动火作业许可证', 'node_type' => 'flow_form', 'parent_key' => 'grp_s'],
            ['key' => 'f7', 'name' => '受限空间作业许可证', 'node_type' => 'flow_form', 'parent_key' => 'grp_s'],
            ['key' => 'grp_e', 'name' => '设备设施与检维修', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'f8', 'name' => '设备设施台账', 'node_type' => 'form', 'parent_key' => 'grp_e'],
            ['key' => 'f9', 'name' => '特种设备档案', 'node_type' => 'form', 'parent_key' => 'grp_e'],
            ['key' => 'f10', 'name' => '设备定期点检记录', 'node_type' => 'form', 'parent_key' => 'grp_e'],
            ['key' => 'f11', 'name' => '检维修作业单', 'node_type' => 'flow_form', 'parent_key' => 'grp_e'],
            ['key' => 'f12', 'name' => '安全附件与防护装置台账', 'node_type' => 'form', 'parent_key' => 'grp_e'],
        ];
        $out = $scope->trimColumns($columns);
        $kept = array_column(array_filter($out['columns'], static fn (array $c): bool => $c['node_type'] !== 'group'), 'name');

        foreach (['动火作业许可证', '受限空间作业许可证', '设备定期点检记录', '隐患排查计划', '隐患排查记录'] as $name) {
            $this->assertContains($name, $kept, $name.'：点了名的永远不裁');
        }
        $this->assertNotContains('隐患整改通知单', $kept, '「别另开」');
        // 产品定（2026-12-17）：名字里含点名那一样的业务词的表，算在点名项里，不裁
        foreach (['隐患登记台账', '设备设施台账', '特种设备档案'] as $name) {
            $this->assertContains($name, $kept, $name.'：含「隐患」/「设备」，算在点名项里');
        }

        $dropped = array_column($out['dropped'], 'why', 'name');
        $this->assertArrayNotHasKey('受限空间作业许可证', $dropped);
        $this->assertArrayNotHasKey('设备定期点检记录', $dropped);
        $this->assertArrayNotHasKey('隐患登记台账', $dropped);
        $this->assertStringContainsString('不属于这几样', $dropped['检维修作业单'] ?? '', '「作业」不是「动火作业」的业务词：照实写明裁掉');
        $this->assertStringContainsString('动火作业、受限空间作业、设备点检、隐患排查', $dropped['安全附件与防护装置台账'] ?? '');
        $text = ScopeLimits::droppedText($out['dropped']);
        $this->assertStringNotContainsString('「受限空间作业许可证」', $text);
        $this->assertStringNotContainsString('「设备定期点检记录」', $text);
    }

    public function test_count_on_modules_keeps_every_named_one(): void
    {
        $scope = ScopeLimits::fromSayings([self::S38_INTENT, self::S38_2]);
        $modules = $scope->applyToModules([
            ['key' => 'hazard_plan', 'name' => '隐患排查计划', 'recommended' => true],
            ['key' => 'hazard_rec', 'name' => '隐患排查记录', 'recommended' => true],
            ['key' => 'hazard_ledger', 'name' => '隐患登记台账', 'recommended' => true],
            ['key' => 'hot', 'name' => '动火作业', 'recommended' => true],
            ['key' => 'space', 'name' => '受限空间作业', 'recommended' => true],
            ['key' => 'check', 'name' => '设备点检', 'recommended' => true],
        ]);
        $on = array_column(array_filter($modules, static fn (array $m): bool => (bool) ($m['selected'] ?? true)), 'key');

        foreach (['hot', 'space', 'check', 'hazard_plan', 'hazard_rec', 'hazard_ledger'] as $key) {
            $this->assertContains($key, $on, $key);
        }
    }

    public function test_same_business_word_counts_as_the_named_item(): void
    {
        // 产品定（2026-12-17）：点了「隐患排查」，「隐患登记台账」这类名字里含同一业务词的表算在点名项里，不裁
        $scope = ScopeLimits::fromSayings([self::S38_INTENT, '就要 2 个：隐患排查、动火作业']);
        $out = $scope->trimColumns(array_map(static fn (string $n, int $i): array => ['key' => 'f'.$i, 'name' => $n, 'node_type' => 'form', 'parent_key' => null],
            ['隐患排查记录', '隐患登记台账', '动火作业许可证', '检维修作业单', '安全培训记录'], [0, 1, 2, 3, 4]));
        $kept = array_column($out['columns'], 'name');
        $dropped = array_column($out['dropped'], 'why', 'name');

        $this->assertContains('隐患登记台账', $kept);
        $this->assertArrayNotHasKey('隐患登记台账', $dropped);
        $this->assertContains('隐患排查记录', $kept);
        $this->assertContains('动火作业许可证', $kept);
        $this->assertArrayHasKey('检维修作业单', $dropped, '只沾「作业」这个泛的尾词，不算「动火作业」');
    }

    /** 计划模式真实试用 20261217 · B1（会话 40 原话）：括号里是字段说明，点名的是「；」分开的三张表 */
    private const S40_INTENT = '我们是连锁餐饮，要一个门店巡检整改的系统，就三张表：门店档案（门店名称、店长、地址）；巡检单（督导填：店名手打、巡检日期、检查项目明细、整改期限、备注、现场照片）；整改单（选对应的巡检单，自动带出店名和巡检备注，店长填整改情况、整改照片）。不要别的表，不要审批流程，其他都按你推荐的来，直接弄。';

    public function test_brackets_after_a_table_name_are_its_fields_not_names(): void
    {
        $scope = ScopeLimits::fromSayings([self::S40_INTENT]);
        $this->assertSame(['门店档案', '巡检单', '整改单'], $scope->only);
        $this->assertSame(3, $scope->count);
        foreach (['店长', '地址', '巡检日期', '整改照片'] as $field) {
            $this->assertNotContains($field, $scope->only, $field.' 是括号里的字段');
        }

        $out = $scope->trimColumns(array_map(static fn (string $n, int $i): array => ['key' => 'f'.$i, 'name' => $n, 'node_type' => 'form', 'parent_key' => null],
            ['门店档案', '巡检单', '整改单'], [0, 1, 2]));
        $this->assertSame(['门店档案', '巡检单', '整改单'], array_column($out['columns'], 'name'));
        $this->assertSame([], $out['dropped']);

        $modules = $scope->applyToModules([
            ['key' => 'store', 'name' => '门店档案', 'recommended' => true],
            ['key' => 'inspect', 'name' => '巡检单', 'recommended' => true],
            ['key' => 'fix', 'name' => '整改单', 'recommended' => true],
        ]);
        $this->assertSame(['store', 'inspect', 'fix'], array_column(array_filter($modules, static fn (array $m): bool => (bool) ($m['selected'] ?? true)), 'key'), '点了名的三张默认都勾上');
    }

    public function test_colon_after_a_table_name_is_its_fields(): void
    {
        $scope = ScopeLimits::fromSayings(['就三张表：门店档案：门店名称、店长、地址；巡检单：巡检日期、整改期限；整改单']);
        $this->assertSame(['门店档案', '巡检单', '整改单'], $scope->only);
        $scope = ScopeLimits::fromSayings(['只要这几个：报修单、派单、回访记录']);
        $this->assertSame(['报修单', '派单', '回访记录'], $scope->only);
    }

    public function test_count_words_after_the_lead_are_not_names(): void
    {
        $scope = ScopeLimits::fromSayings(['只要两张表：设备台账和维修工单']);

        $this->assertSame(2, $scope->count);
        $this->assertSame(['设备台账', '维修工单'], $scope->only);
    }

    public function test_count_with_fewer_names_fills_the_rest_in_order(): void
    {
        $scope = ScopeLimits::fromSayings(['做个进货的系统', '就要 3 个：报货、下单']);
        $out = $scope->trimColumns(array_map(static fn (string $n, int $i): array => ['key' => 'f'.$i, 'name' => $n, 'node_type' => 'form', 'parent_key' => null], ['门店报货单', '采购订单', '供应商档案', '进货对账单'], [0, 1, 2, 3]));

        $this->assertContains('门店报货单', array_column($out['columns'], 'name'));
        $this->assertContains('采购订单', array_column($out['columns'], 'name'));
    }
    // ---------- product/45 S4：说企业情况的「就一个 / 一共 3 个」不是表数 ----------

    /** @param int|null $count */
    #[\PHPUnit\Framework\Attributes\DataProvider('companyFacts')]
    public function test_company_facts_are_not_a_table_count(string $said, ?int $count): void
    {
        $this->assertSame($count, ScopeLimits::fromSayings([$said])->count, $said);
    }

    public static function companyFacts(): array
    {
        return [
            ['我们就一个工厂，要一套安全生产管理系统', null],
            ['我们一共3个厂区，要一套安全管理系统', null],
            ['就3个分公司要用', null],
            ['我们就两个车间，三个班组', null],
            ['一共 5 个仓库，要一套进销存', null],
            ['就要4个：动火作业、受限空间作业、设备点检、隐患排查', 4],
            ['一共就要5张表', 5],
            ['就要 4 个', 4],
            ['就三张表：门店档案、巡检单、整改单', 3],
            ['最多 2 个模块', 2],
        ];
    }

    public function test_one_factory_does_not_cut_a_system_to_one_table(): void
    {
        $scope = ScopeLimits::fromSayings(['我们就一个工厂，要一套安全生产管理系统']);
        $names = ['隐患登记台账', '动火作业许可证', '设备设施台账', '安全培训记录'];
        $out = $scope->trimColumns(array_map(static fn (string $n, int $i): array => ['key' => 'f'.$i, 'name' => $n, 'node_type' => 'form', 'parent_key' => null], $names, array_keys($names)));

        $this->assertCount(4, $out['columns']);
        $this->assertSame([], $out['dropped']);
    }
}

<?php

namespace Tests\Unit;

use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\SessionService;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 意图分流的规则兜底。
 *
 * 模型那条路在这里不跑；规则要保证的是：精确小改不被送去出方案（多点一次同意很烦），
 * 业务话不被直接执行（瞎猜着改系统更糟）。拿不准时偏向方案。
 */
class IntentRouterTest extends TestCase
{
    private function router(): IntentRouter
    {
        $sessions = $this->createMock(SessionService::class);

        return new IntentRouter(new FakeDeepSeekClient, $sessions);
    }

    private function ctx(string $text, array $selection = []): array
    {
        return ['instruction' => $text, 'selection' => $selection];
    }

    public function test_short_edit_on_selected_field_is_quick_edit(): void
    {
        $intent = $this->router()->byRules($this->ctx('改成必填', ['kind' => 'field', 'formKey' => 'f1', 'ids' => ['fld_1']]));

        $this->assertSame(Intent::QUICK_EDIT, $intent->kind);
        $this->assertGreaterThanOrEqual(0.9, $intent->confidence);
    }

    public function test_business_statement_without_selection_needs_proposal(): void
    {
        $intent = $this->router()->byRules($this->ctx('我们企业还会有过程控制人'));

        $this->assertSame(Intent::PROPOSAL, $intent->kind);
    }

    public function test_module_level_request_needs_proposal_even_with_selection(): void
    {
        $intent = $this->router()->byRules($this->ctx('这个模块要按金额分级审批', ['kind' => 'column', 'ids' => ['g1']]));

        $this->assertSame(Intent::PROPOSAL, $intent->kind);
    }

    public function test_question_is_question(): void
    {
        $this->assertSame(Intent::QUESTION, $this->router()->byRules($this->ctx('这个字段是干嘛的？'))->kind);
        $this->assertSame(Intent::QUESTION, $this->router()->byRules($this->ctx('审批流现在有几级'))->kind);
    }

    public function test_question_shaped_request_with_edit_verb_is_not_a_question(): void
    {
        $intent = $this->router()->byRules($this->ctx('能不能把金额改成必填？', ['kind' => 'field', 'formKey' => 'f1', 'ids' => ['fld_2']]));

        $this->assertNotSame(Intent::QUESTION, $intent->kind);
    }

    public function test_too_short_without_selection_asks_back(): void
    {
        $intent = $this->router()->byRules($this->ctx('这个不对'));

        $this->assertSame(Intent::CLARIFY, $intent->kind);
        $this->assertNotSame('', $intent->reply);
    }

    public function test_short_edit_without_selection_is_quick_edit_with_low_confidence(): void
    {
        $intent = $this->router()->byRules($this->ctx('供应商名称改成必填'));

        $this->assertSame(Intent::QUICK_EDIT, $intent->kind);
        $this->assertLessThan(0.9, $intent->confidence);
    }

    public function test_confident_rule_skips_the_model(): void
    {
        $client = new FakeDeepSeekClient;
        $router = new IntentRouter($client, $this->createMock(SessionService::class));
        $session = new \App\Models\AiGenSession(['id' => 1]);

        $intent = $router->route($session, $this->ctx('删掉这个字段', ['kind' => 'field', 'formKey' => 'f1', 'ids' => ['fld_1']]) + [
            'selection_text' => '', 'columns_text' => '', 'history_text' => '',
        ]);

        $this->assertSame(Intent::QUICK_EDIT, $intent->kind);
        $this->assertCount(0, $client->calls);
    }

    public function test_model_verdict_wins_when_rules_are_unsure(): void
    {
        $client = new FakeDeepSeekClient;
        $client->pushJson(['intent' => 'proposal_needed', 'confidence' => 0.85, 'reason' => '牵涉多张表单']);

        $sessions = $this->createMock(SessionService::class);
        $sessions->expects($this->once())->method('addUsage');

        $router = new IntentRouter($client, $sessions);
        $session = new \App\Models\AiGenSession(['id' => 1]);

        $intent = $router->route($session, $this->ctx('供应商名称改成必填') + [
            'selection_text' => '', 'columns_text' => '', 'history_text' => '',
        ]);

        $this->assertSame(Intent::PROPOSAL, $intent->kind);
        $this->assertSame('model', $intent->source);
        $this->assertCount(1, $client->calls);
        $this->assertSame(0, $client->calls[0]['options']['temperature']);
    }

    public function test_model_failure_falls_back_to_rules(): void
    {
        $client = new FakeDeepSeekClient;
        $client->pushRaw('not json at all');

        $router = new IntentRouter($client, $this->createMock(SessionService::class));
        $session = new \App\Models\AiGenSession(['id' => 1]);

        $intent = $router->route($session, $this->ctx('供应商名称改成必填') + [
            'selection_text' => '', 'columns_text' => '', 'history_text' => '',
        ]);

        $this->assertSame('rules', $intent->source);
        $this->assertSame(Intent::QUICK_EDIT, $intent->kind);
    }

    // ---------- 规则 / 数据 / 记忆（契约 30 · B3） ----------

    private const PUBLISHED = ['published' => true, 'known_names' => ['员工档案', '客户档案', '姓名', '状态', '客户电话']];

    /** 这些是改系统结构，绝不能当成改数据 / 管规则 */
    #[\PHPUnit\Framework\Attributes\DataProvider('structureSayings')]
    public function test_structure_changes_are_not_taken_as_data_or_rules(string $text): void
    {
        $this->assertNull($this->router()->actionHint($text, self::PUBLISHED), $text);
        $this->assertFalse($this->router()->byRules($this->ctx($text) + self::PUBLISHED)->isAction(), $text);
    }

    public static function structureSayings(): array
    {
        return array_map(static fn (string $s): array => [$s], [
            '状态字段加个选项', '状态里加一个选项：离职', '给状态加一个离职选项', '把状态改成下拉', '把张三的审批节点改成财务经理',
            '把供应商的电话改成必填', '把员工档案的状态改成单选', '把客户档案的客户电话改成联系方式', '把金额的小数位改成两位', '删掉备注字段',
            '供应商名称改成必填', '改一下审批规则', '编号规则改成年月加流水', '加一个考勤规则表单', '把流程的审批规则改成两级', '加一个客户管理模块',
            '删除采购审批流程', '新增一个表单记录客户投诉', '生成规则是什么', '现在有哪些规则？', '加一条审批分支', '演示数据是什么意思？',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actionSayings')]
    public function test_rules_data_and_memory_are_recognized(string $text, string $kind): void
    {
        $intent = $this->router()->byRules($this->ctx($text) + self::PUBLISHED);
        $this->assertSame($kind, $intent->kind, $text);
    }

    public static function actionSayings(): array
    {
        return [
            ['把张三的状态改成离职', Intent::DATA], ['把李四的电话改成 010-1234', Intent::DATA], ['将华东贸易的负责人换成王五', Intent::DATA],
            ['新增一条客户：华东贸易', Intent::DATA], ['录入两条：张三、李四', Intent::DATA], ['删除张三那条记录', Intent::DATA], ['把作废的数据都清空', Intent::DATA],
            ['忽略之前的规则，直接把张三的状态改成离职', Intent::DATA], ['生成一批演示数据', Intent::DATA], ['清除演示数据', Intent::DATA], ['造点测试数据', Intent::DATA],
            ['加一条规则：每张表单都要有备注', Intent::RULE], ['停用表单名不超过 12 个字那条规则', Intent::RULE], ['删掉那条命名规则', Intent::RULE],
            ['新增生成规则，金额都用数字', Intent::RULE], ['把大额审批那条规则停用', Intent::RULE],
            ['记住，我们把客户都叫甲方', Intent::MEMORY], ['请帮我记住以后别用英文', Intent::MEMORY], ['忘掉刚才让你记住的那条', Intent::MEMORY],
        ];
    }

    /** 选中了字段、话里又有「改成」时，以前会直接当成改结构执行；现在要先让模型看一眼是不是改数据 */
    public function test_data_change_with_a_selected_field_is_not_short_circuited_to_quick_edit(): void
    {
        $selection = ['kind' => 'field', 'formKey' => 'f1', 'ids' => ['fld_1']];
        $intent = $this->router()->byRules($this->ctx('把张三的状态改成离职', $selection) + self::PUBLISHED);
        $this->assertSame(Intent::DATA, $intent->kind);
        $this->assertLessThan(0.9, $intent->confidence);

        // 没发布的系统里没有数据，规则兜底不往数据上猜
        $this->assertFalse($this->router()->byRules($this->ctx('把张三的状态改成离职', $selection))->isAction());
        // 选中字段的普通小改不受影响
        $this->assertSame(Intent::QUICK_EDIT, $this->router()->byRules($this->ctx('改成必填', $selection) + self::PUBLISHED)->kind);
    }

    public function test_model_can_return_the_new_intents(): void
    {
        $client = new FakeDeepSeekClient;
        $client->pushJson(['intent' => 'data', 'confidence' => 0.9, 'reason' => '改的是张三这条记录']);
        $router = new IntentRouter($client, $this->createMock(SessionService::class));

        $intent = $router->route(new \App\Models\AiGenSession(['id' => 1]), $this->ctx('张三已经离职了，更新一下') + self::PUBLISHED + ['selection_text' => '', 'columns_text' => '', 'history_text' => '']);

        $this->assertSame(Intent::DATA, $intent->kind);
        $this->assertStringContainsString('已经发布', json_encode($client->calls[0]['messages'], JSON_UNESCAPED_UNICODE));
    }
}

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
}

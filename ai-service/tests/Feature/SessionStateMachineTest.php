<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\TokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private function service(): SessionService
    {
        return app(SessionService::class);
    }

    public function test_generation_produces_a_versioned_blueprint_awaiting_confirmation(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        $this->assertSame(Stage::Intent, $session->stage);

        $service->beginGeneration($session, Stage::Clarify);
        $this->assertSame(SessionStatus::Generating, $session->refresh()->status);

        $record = $service->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'crm',
            'app' => ['name' => 'CRM客户管理'],
            'modules' => [['key' => 'customer', 'name' => '客户管理']],
        ]), 5);

        $this->assertSame(1, $record->version);
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->refresh()->status);
        $this->assertSame('crm', $session->domain);
    }

    public function test_confirming_a_stage_advances_to_the_next_stage(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        $service->beginGeneration($session, Stage::Clarify);
        $service->completeGeneration($session, Stage::Clarify, Blueprint::fromArray(['domain' => 'crm']), 5);
        $service->confirmStage($session, 5);

        $this->assertSame(Stage::Outline, $session->refresh()->stage);
        $this->assertSame(SessionStatus::Active, $session->status);
    }

    public function test_a_busy_session_rejects_a_second_generation_request(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        $service->beginGeneration($session, Stage::Clarify);

        $this->expectException(StageConflictException::class);
        $service->beginGeneration($session, Stage::Clarify);
    }

    public function test_stage_guard_blocks_work_whose_upstream_is_unconfirmed(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        // outline 还没确认就想生成字段
        try {
            $service->assertStageReady($session, Stage::Fields);
            $this->fail('未确认上游阶段时应当拒绝');
        } catch (StageConflictException $e) {
            $this->assertStringContainsString('目录树', $e->getMessage());
        }
    }

    public function test_precheck_cannot_be_confirmed_while_issues_remain(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        $service->beginGeneration($session, Stage::Precheck);
        $service->completeGeneration($session, Stage::Precheck, Blueprint::fromArray([
            'precheck' => ['passed' => false, 'issues' => [['code' => 'field.type.unknown']]],
        ]), 5);

        $this->expectException(StageConflictException::class);
        $service->confirmStage($session, 5);
    }

    public function test_token_usage_accumulates_across_calls(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        $service->addUsage($session, new TokenUsage(100, 50, 150, 80, 20), 'deepseek-chat');
        $service->addUsage($session, new TokenUsage(10, 5, 15, 0, 10), 'deepseek-chat');

        $usage = TokenUsage::fromArray($session->refresh()->token_usage);

        $this->assertSame(165, $usage->totalTokens);
        $this->assertSame(80, $usage->cacheHitTokens);
        $this->assertSame('deepseek-chat', $session->model);
    }

    public function test_revert_copies_a_historical_version_forward(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');

        $service->beginGeneration($session, Stage::Outline);
        $first = $service->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'columns' => [['key' => 'grp_a', 'name' => '分组A', 'node_type' => 'group']],
        ]), 5);
        $service->confirmStage($session, 5);

        $service->beginGeneration($session, Stage::Outline);
        $service->completeGeneration($session, Stage::Outline, Blueprint::fromArray(['columns' => []]), 5);

        $service->revertTo($session, $first, 5);

        $latest = app(BlueprintRepository::class)->latest($session->refresh());

        $this->assertCount(1, $latest->columns());
        $this->assertSame(Stage::Outline, $session->stage);
    }

    public function test_undo_in_the_studio_leaves_a_line_in_the_chat(): void
    {
        $service = $this->service();
        $session = $service->create(1, 5, '我要一个CRM管理系统');
        $session->update(['mode' => 'studio']);
        $first = app(BlueprintRepository::class)->save($session, Stage::Outline, Blueprint::fromArray(['columns' => []]), 'ai', 5);

        $service->revertTo($session->refresh(), $first, 5);

        $say = $session->messages()->where('role', 'system')->latest('id')->first();
        $this->assertSame('已撤回，系统回到了第 1 版的样子。', $say?->content);
        $this->assertTrue((bool) $say->is_conversation);
    }
}

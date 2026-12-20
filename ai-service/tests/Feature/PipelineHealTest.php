<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Jobs\RunPipelineJob;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 失联自愈只能在真的失联时触发。
 *
 * 守住的场景：同意方案 / 直接修改之后，commit 把相位拨到 generating、等前端来派
 * 流水线；这一刻会话上挂着的还是上一轮的 done 进度。读接口顺手做的自愈不能把它
 * 当成失联 —— 否则刚改完就被打回「待修正」，流水线一次都没跑。
 */
class PipelineHealTest extends TestCase
{
    use RefreshDatabase;

    private function sessionAfterOutline(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '做一套生产管理系统', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'manufacturing',
            'app' => ['name' => '生产管理'],
            'modules' => [['key' => 'production', 'name' => '生产']],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '生产管理'],
            'columns' => [
                ['key' => 'grp_prod', 'name' => '生产', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_wo', 'name' => '生产工单', 'node_type' => 'form', 'parent_key' => 'grp_prod', 'order' => 2],
            ],
        ]), 42);
        $sessions->confirmStage($session, 42);

        return $session->refresh();
    }

    /** 把会话摆成「commit 刚结束、等前端派流水线」的样子 */
    private function justCommitted(AiGenSession $session, Carbon $heartbeat, Carbon $updated): AiGenSession
    {
        $finishedProgress = [
            'status' => PipelineProgress::DONE,
            'stage' => Stage::Precheck->value,
            'stage_label' => Stage::Precheck->label(),
            'stages' => [],
            'message' => '生成完成',
            'started_at' => $heartbeat->copy()->subMinutes(3)->toIso8601String(),
            'finished_at' => $heartbeat->toIso8601String(),
            'stop_requested' => false,
        ];

        AiGenSession::query()->whereKey($session->id)->update([
            'stage' => Stage::Relations->value,
            'status' => SessionStatus::Active->value,
            'phase' => SessionPhase::Generating->value,
            'progress_json' => json_encode($finishedProgress),
            'heartbeat_at' => $heartbeat,
            'updated_at' => $updated,
        ]);

        return $session->refresh();
    }

    public function test_a_freshly_committed_session_with_an_old_finished_progress_is_not_healed(): void
    {
        $session = $this->sessionAfterOutline();
        // 心跳是上一轮流水线十分钟前留下的；updated_at 是刚才的 commit
        $session = $this->justCommitted($session, now()->subMinutes(10), now());

        $healed = app(PipelineService::class)->healStale($session);

        $this->assertFalse($healed);
        $this->assertSame(SessionPhase::Generating, $session->refresh()->phaseOrDerived());
        $this->assertNull($session->last_error);
    }

    public function test_a_session_nobody_touched_for_long_is_released(): void
    {
        $session = $this->sessionAfterOutline();
        $old = now()->subMinutes(PipelineProgress::STALE_AFTER_SECONDS / 60 + 5);
        $session = $this->justCommitted($session, $old, $old);

        $healed = app(PipelineService::class)->healStale($session);

        $this->assertTrue($healed);
        $this->assertNotSame(SessionPhase::Generating, $session->refresh()->phaseOrDerived());
        $this->assertNotNull($session->last_error);
    }

    public function test_a_running_pipeline_with_a_live_heartbeat_is_left_alone(): void
    {
        $session = $this->sessionAfterOutline();
        $session = $this->justCommitted($session, now()->subMinutes(20), now()->subMinutes(20));

        // 后台刚刚把它排上队：进度 queued、心跳是现在
        PipelineProgress::queued($session, 42);

        $this->assertFalse(app(PipelineService::class)->healStale($session->refresh()));
        $this->assertSame(PipelineProgress::QUEUED, $session->refresh()->progress_json['status']);
    }

    public function test_start_after_commit_queues_the_pipeline_instead_of_declaring_it_done(): void
    {
        $session = $this->sessionAfterOutline();
        $session = $this->justCommitted($session, now()->subMinutes(10), now());

        Queue::fake();
        $pipeline = app(PipelineService::class);

        // 读接口先来一次（前端 reloadAll），再派流水线（前端 runPipeline）
        $this->assertFalse($pipeline->healStale($session));

        $this->assertTrue($pipeline->start($session->refresh(), 42));
        $this->assertSame(PipelineProgress::QUEUED, $session->refresh()->progress_json['status']);
        Queue::assertPushed(RunPipelineJob::class, 1);
    }

    /** 按停之后点「接着生成」必须真的接着跑；自检没过的「待修正」仍然算跑完 */
    public function test_start_resumes_a_pipeline_the_user_stopped(): void
    {
        $session = $this->sessionAfterOutline();
        Queue::fake();
        $pipeline = app(PipelineService::class);

        $session->update(['phase' => SessionPhase::Generating->value]);
        PipelineProgress::queued($session, 42);
        PipelineProgress::finished($session, PipelineProgress::ABORTED, '已停止');
        $pipeline->markStopped($session);
        $this->assertSame(SessionPhase::NeedsFix, $session->refresh()->phaseOrDerived());

        $this->assertTrue($pipeline->start($session, 42));
        Queue::assertPushed(RunPipelineJob::class, 1);

        PipelineProgress::finished($session->refresh(), PipelineProgress::DONE, '生成完成');
        $session->update(['phase' => SessionPhase::NeedsFix->value]);
        $this->assertFalse($pipeline->start($session->refresh(), 42));
    }
}

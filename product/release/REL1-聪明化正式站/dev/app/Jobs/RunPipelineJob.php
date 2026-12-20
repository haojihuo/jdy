<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Generation\Turn\TurnStream;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiGenSession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把流水线（字段 → 关联 → 产物 → 预检）在后台一口气跑完。
 *
 * 以前这条链跑在浏览器那条 HTTP 长连接里：网关 60 秒超时一到就断，用户刷新页面
 * 又会再起一条，几分钟下来同一会话上挂着好几个生成进程，整台机器都跟着卡。
 * 现在 HTTP 只负责「按一下开始」，跑是队列 worker 的事；浏览器读的是会话上的进度。
 *
 * 过程同时写进回合事件流：每一格开始 / 结束的状态行、系统叙述的深度思考、每张表单
 * 做完的 item_done。对话区和画布据此直播；进度快照（progress_json）照旧，刷新页面
 * 的轮询退路还在。
 */
class RunPipelineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use \App\Jobs\Concerns\SessionMutex;

    /** 一次完整生成的上限。几十张表单的系统十来分钟是常态，给到半小时 */
    public int $timeout = 1800;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    /** 正常最多四段；跑到第十二圈说明状态没在前进 */
    private const MAX_ROUNDS = 12;

    public function __construct(
        public readonly int $sessionId,
        public readonly ?int $userId,
    ) {}

    public function handle(PipelineService $pipeline, BlueprintRepository $blueprints): void
    {
        try {
            // 同一会话同一时刻只跑一个后台任务（见 SessionMutex）
            $this->withSessionLock($this->sessionId, fn () => $this->runLocked($pipeline, $blueprints));
        } finally {
            // 门禁（PlanGate）开工时占的「同时运行的生成任务」槽位：跑完就还（超时被杀的靠 billing 按 ttl 回收）
            app(\App\Billing\AiBilling::class)->releaseRun($this->sessionId);
            // 统一点数：搭系统开工时冻结的点数，做完了结算、失败 / 停止全退，停在等确认的留着（PointsGate）
            \App\Billing\PointsGate::finishBuild($this->sessionId);
        }
    }

    private function runLocked(PipelineService $pipeline, BlueprintRepository $blueprints): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }
        UsageContext::current()->set((int) $session->company_id, (int) $session->user_id, UsageContext::SCENE_GENERATE, 'gen_session', (int) $session->id);

        $turn = TurnStream::resume($session) ?? TurnStream::begin($session, 'pipeline', ['label' => '正在生成']);

        try {
            TurnContext::run($turn, function (TurnStream $turn) use ($session, $pipeline, $blueprints): void {
                // 用户选的模型 / 深度思考只在这一次任务里生效，跑完还原（worker 常驻）
                ModelScope::run($session->prefs_json, fn () => $this->runRounds($turn, $session, $pipeline, $blueprints));
            });
        } catch (Throwable $e) {
            // runRounds 自己把进度和会话收好了；这里只是不让异常把 worker 打死
            Log::warning('ai.pipeline.job_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
        }
    }

    private function runRounds(TurnStream $turn, AiGenSession $session, PipelineService $pipeline, BlueprintRepository $blueprints): void
    {
        $opened = $this->openingThinking($session, $blueprints);
        // 整套已经做好过（改完一句话接着重查）：不再从头念一遍「表单已就绪、开始配置审批流」
        $recheck = $opened === null && $blueprints->latest($session)->precheckPassed();

        if ($opened !== null) {
            $turn->thinking($opened);
        }

        for ($i = 0; $i < self::MAX_ROUNDS; $i++) {
            $session->refresh();

            if (PipelineProgress::stopRequested($session)) {
                PipelineProgress::finished($session, PipelineProgress::ABORTED, '已停止');
                $pipeline->markStopped($session);
                $turn->statusDone('pipeline', '已按您的要求停止');
                $turn->finish(['result' => 'aborted']);

                return;
            }

            $stage = $session->stage;
            $before = $blueprints->latest($session);

            PipelineProgress::stageStarted($session, $stage, $this->totalFor($stage, $before));

            if (! $recheck && ($i > 0 || $opened === null)) {
                $turn->thinking(TurnNarrator::stageStarting($stage));
            }

            $turn->status($stage->value, TurnNarrator::stageStatus($stage));
            $turn->progress(PipelineProgress::present($session->refresh()) ?? []);

            try {
                $result = $pipeline->advance($session, $this->userId);
            } catch (Throwable $e) {
                Log::warning('ai.pipeline.job_failed', [
                    'session_id' => $session->id,
                    'stage' => $stage->value,
                    'error' => $e->getMessage(),
                ]);

                PipelineProgress::finished($session->refresh(), PipelineProgress::FAILED, $e->getMessage());

                // 让 TurnContext::run 把回合标成失败
                throw $e;
            }

            $session->refresh();
            PipelineProgress::stageDone($session, $result['stage'], $result['record']?->version);

            $after = $blueprints->latest($session);
            $turn->statusDone($stage->value, TurnNarrator::stageDoneStatus($stage));
            if (! $recheck) {
                $this->afterStageThinking($turn, $stage, $after);
            }
            $turn->progress(PipelineProgress::present($session->refresh()) ?? []);

            if ($result['done']) {
                PipelineProgress::finished($session, PipelineProgress::DONE, '生成完成');
                $turn->progress(PipelineProgress::present($session->refresh()) ?? []);
                $turn->say($recheck ? \App\Domain\Generation\Modify\ExecutionReport::recheckText($session, $after->precheckPassed()) : TurnNarrator::pipelineDone(
                    count($after->formColumns()),
                    count($after->approvalFlows()),
                    count($after->printTemplates()),
                    $after->precheckPassed(),
                    \App\Domain\Generation\Plan\EditMode::published($session),
                ));
                $turn->finish(['result' => 'pipeline']);

                return;
            }
        }

        $message = '生成流程没有继续推进，请让 AI 自己修一轮或直接下指令';
        PipelineProgress::finished($session->refresh(), PipelineProgress::FAILED, $message);
        $turn->fail($message);
    }

    /**
     * 开场白。从字段那一格开始（刚确认目录）就复述一遍目录规模；从中段开始
     * （改完一句话接着重跑）就不说「用户已确认」—— 他没有。
     */
    private function openingThinking(AiGenSession $session, BlueprintRepository $blueprints): ?string
    {
        if ($session->stage !== Stage::Fields) {
            return null;
        }

        $blueprint = $blueprints->latest($session);
        $modules = count(array_filter(
            $blueprint->modules(),
            static fn (array $m): bool => (bool) ($m['selected'] ?? $m['recommended'] ?? false),
        ));

        return TurnNarrator::outlineConfirmed(
            count($blueprint->formColumns()),
            $modules,
            count($blueprint->flowFormColumns()),
        );
    }

    /** 一格跑完，用事实说一句：几张表单好了、几处要补 */
    private function afterStageThinking(TurnStream $turn, Stage $stage, Blueprint $blueprint): void
    {
        if ($stage === Stage::Fields) {
            $failed = count((array) $blueprint->get('field_failures', []));
            $done = count($blueprint->forms());
            $turn->thinking(TurnNarrator::fieldsDone($done, $failed));

            return;
        }

        if ($stage === Stage::Precheck) {
            $issues = count(array_filter(
                $blueprint->precheckIssues(),
                static fn (array $issue): bool => ($issue['level'] ?? '') === 'error',
            ));
            $turn->thinking(TurnNarrator::precheckResult($blueprint->precheckPassed(), $issues));
        }
    }

    /** 这一格按项计数时一共几项：字段按还没有字段的表单数；其余不按项 */
    private function totalFor(Stage $stage, Blueprint $blueprint): int
    {
        if ($stage !== Stage::Fields) {
            return 0;
        }

        $missing = 0;

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key !== '' && $blueprint->fields($key) === []) {
                $missing++;
            }
        }

        return $missing;
    }

    public function failed(?Throwable $e): void
    {
        $this->releaseSessionLock($this->sessionId);

        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }

        PipelineProgress::finished($session, PipelineProgress::FAILED, $e?->getMessage() ?? '后台任务异常退出');
        app(PipelineService::class)->healStale($session->refresh(), true);
        TurnStream::resume($session->refresh())?->fail($e?->getMessage() ?? '后台任务异常退出');
    }
}

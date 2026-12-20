<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Attachments\AttachmentWaiter;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\OutlineService;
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
 * 需求澄清的两段后台工作：
 *
 *  - generate：理解需求 → （调用专家）→ 模型 thinking 流 → 问题卡
 *  - review：  用户答完 → 需求复核 → 明确则接着规划目录；不明确则出追问卡
 *
 * 过程全部写进回合事件流，浏览器尾随着看；刷新页面接着看。
 */
class RunClarifyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use \App\Jobs\Concerns\SessionMutex;

    public const ACTION_GENERATE = 'generate';

    public const ACTION_REVIEW = 'review';

    public int $timeout = 900;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    public function __construct(
        public readonly int $sessionId,
        public readonly ?int $userId,
        public readonly string $action = self::ACTION_GENERATE,
        public readonly ?string $supplement = null,
    ) {
        // 契约 37：对话单独排队，不排在半小时的生成任务后面
        if (($queue = (string) config('cube_build.chat_queue', '')) !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(ClarifyService $clarify, OutlineService $outline, BlueprintRepository $blueprints): void
    {
        // 同一会话同一时刻只跑一个后台任务（见 SessionMutex）
        $this->withSessionLock($this->sessionId, fn () => $this->runLocked($clarify, $outline, $blueprints));
    }

    private function runLocked(ClarifyService $clarify, OutlineService $outline, BlueprintRepository $blueprints): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }
        UsageContext::current()->set((int) $session->company_id, (int) $session->user_id, UsageContext::SCENE_GENERATE, 'gen_session', (int) $session->id);

        $turn = TurnStream::resume($session) ?? TurnStream::begin($session, 'clarify', ['label' => '理解需求']);

        try {
            TurnContext::run($turn, function (TurnStream $turn) use ($session, $clarify, $outline, $blueprints): void {
                // 用户选的模型 / 深度思考只在这一次任务里生效，跑完还原（worker 常驻）
                ModelScope::run($session->prefs_json, function () use ($turn, $session, $clarify, $outline, $blueprints): void {
                    if ($this->action === self::ACTION_REVIEW) {
                        $this->review($turn, $session, $clarify, $outline, $blueprints);
                    } else {
                        $this->generate($turn, $session, $clarify);
                    }
                });
            });
        } catch (Throwable $e) {
            Log::warning('ai.clarify.job_failed', [
                'session_id' => $session->id,
                'action' => $this->action,
                'error' => $e->getMessage(),
            ]);
            RunOutlineJob::releaseSession($session, $e);
        }
    }

    private function generate(TurnStream $turn, AiGenSession $session, ClarifyService $clarify): void
    {
        $turn->status('understand', TurnNarrator::UNDERSTANDING);
        $messageId = (int) $turn->meta('user_message_id');

        // 从对话框发来的（统一发送）：先等这条消息的附件读完，再给需求匹配专家。
        // 老入口建会话时已经匹配过，不走这里
        if ($messageId > 0) {
            app(AttachmentWaiter::class)->wait($turn, (int) $session->company_id, (int) $session->id, $messageId);
            ModelScope::withoutDeepThink(static fn () => app(SessionExpert::class)->ensureRouted($session));
            $session->refresh();
        }

        if ($session->hasExpert()) {
            $turn->status('expert', TurnNarrator::CALLING_EXPERT);
            $turn->statusDone('expert', TurnNarrator::expertDone($session));
        } else {
            $turn->status('expert', TurnNarrator::NO_EXPERT, 'done');
        }

        $record = $clarify->generate($session, $this->supplement);

        $turn->statusDone('understand', '需求理解完成');
        $turn->card('clarify', ['version' => $record->version]);
        $turn->finish(['result' => 'clarify']);
    }

    private function review(
        TurnStream $turn,
        AiGenSession $session,
        ClarifyService $clarify,
        OutlineService $outline,
        BlueprintRepository $blueprints,
    ): void {
        // 在对话框里说「按推荐来」：先把推荐答案填上，再照常复核；话里打字答了的题按他答的选
        $adopting = $turn->meta('adopt') === true;
        $typedCount = 0;
        if ($adopting) {
            $typed = $turn->meta('typed_answers');
            $typedCount = is_array($typed) ? count($typed) : 0;
            $clarify->adoptRecommended($session, false, $this->userId, is_array($typed) ? $typed : []);
            $session->refresh();
        }

        $current = $blueprints->latest($session);
        $digest = ClarifyService::answerDigest($current);
        $customCount = 0;

        foreach ($current->answers() as $picked) {
            foreach (is_array($picked) ? $picked : [$picked] as $value) {
                if (ClarifyService::isCustomAnswer($value)) {
                    $customCount++;
                }
            }
        }

        $digestText = implode('；', array_map(
            static fn (array $d): string => ($d['question'] ?? '').'→'.implode('、', is_array($d['answer'] ?? null) ? $d['answer'] : []),
            array_slice($digest, 0, 6),
        ));

        $adoptedCount = $adopting ? max(0, count($digest) - $typedCount) : 0;
        // 复测 F5 · G2：在卡片上点「按推荐答案」（不是在对话框里说）不经过 adopt：按蓝图记的「哪些是他自己选的」算，
        // 没自己选的题都是推荐答案带出来的，不能写成「用户已回答 N 题」
        if (! $adopting && $session->isStudio() && is_array($current->get('chosen_answers'))) {
            $own = count(array_filter($current->get('chosen_answers'), static fn ($v): bool => (array) $v !== []));
            $adoptedCount = max(0, count($digest) - $own);
        }

        $turn->thinking(TurnNarrator::answersReceived(count($digest), $digestText, $customCount, $adoptedCount));
        $turn->status('review', TurnNarrator::REVIEWING);

        $result = $clarify->review($session, $this->userId);

        if (! $result['clear']) {
            $turn->thinking(TurnNarrator::requirementsUnclear($result['points']));
            $turn->statusDone('review', '还有几处需要和您确认');
            $turn->say(TurnNarrator::FOLLOW_UP_READY, ['card' => 'follow_up']);
            $turn->card('follow_up', ['version' => $result['record']?->version, 'points' => $result['points']]);
            $turn->finish(['result' => 'follow_up']);

            return;
        }

        $turn->thinking(TurnNarrator::requirementsClear());
        $turn->statusDone('review', '需求已明确');

        RunOutlineJob::planOutline($turn, $session, $outline);
        $turn->finish(['result' => 'outline']);
    }

    public function failed(?Throwable $e): void
    {
        $this->releaseSessionLock($this->sessionId);

        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }

        TurnStream::resume($session)?->fail($e?->getMessage() ?? '后台任务异常退出');
        RunOutlineJob::releaseSession($session, $e ?? new \RuntimeException('后台任务异常退出'));
    }
}

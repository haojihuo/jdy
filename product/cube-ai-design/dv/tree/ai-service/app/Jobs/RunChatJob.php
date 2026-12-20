<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Actions\Data\PublishedForms;
use App\Domain\Attachments\AttachmentWaiter;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Generation\Turn\TurnStream;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 工作台里的一句对话，在后台跑：
 *
 *  - chat：   意图判断（模型 thinking 流）→ 直接改 / 出方案 / 回答 / 反问
 *  - answer： 用户点选了方案里的问题答案 → 带着答案重出一版方案
 *  - refine： 用户对方案提了意见 → 改进方案
 *
 * 过程写进回合事件流；改完需要接着跑流水线的话（新增了表单等），这里直接把流水线
 * 拉起来 —— 浏览器刷新也不会丢这一步。
 */
class RunChatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use \App\Jobs\Concerns\SessionMutex;

    public const ACTION_CHAT = 'chat';

    public const ACTION_ANSWER = 'answer';

    public const ACTION_REFINE = 'refine';

    public int $timeout = 900;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    /**
     * @param  array<string, mixed>  $selection
     * @param  array<string, string>  $answers
     */
    public function __construct(
        public readonly int $sessionId,
        public readonly ?int $userId,
        public readonly string $action,
        public readonly string $text = '',
        public readonly array $selection = [],
        public readonly ?int $proposalId = null,
        public readonly array $answers = [],
    ) {
        // 契约 37：对话单独排队，不排在半小时的生成任务后面
        if (($queue = (string) config('cube_build.chat_queue', '')) !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(ChatService $chat, ProposalService $proposals, PipelineService $pipeline): void
    {
        // 同一会话同一时刻只跑一个后台任务（见 SessionMutex）
        $this->withSessionLock($this->sessionId, fn () => $this->runLocked($chat, $proposals, $pipeline));
    }

    private function runLocked(ChatService $chat, ProposalService $proposals, PipelineService $pipeline): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }
        UsageContext::current()->set((int) $session->company_id, (int) ($this->userId ?? $session->user_id), UsageContext::SCENE_CHAT, 'gen_session', (int) $session->id);

        $turn = TurnStream::resume($session) ?? TurnStream::begin($session, 'chat', ['label' => '正在理解您的要求']);

        try {
            // 用户选的模型 / 深度思考只在这一次任务里生效，跑完还原（worker 常驻）
            $result = TurnContext::run($turn, fn (TurnStream $turn): array => ModelScope::run(
                $session->prefs_json,
                fn (): array => $this->run($turn, $session, $chat, $proposals),
            ));
        } catch (Throwable $e) {
            Log::warning('ai.chat.job_failed', [
                'session_id' => $session->id,
                'action' => $this->action,
                'error' => $e->getMessage(),
            ]);
            // 回合已由 TurnContext::run 标成失败；这里只把会话状态放出来
            RunOutlineJob::releaseSession($session, $e);

            return;
        }

        // 改动牵出了后续阶段（例如新加了一张表单要生成字段）：对话回合已经收口，
        // 直接把流水线拉起来。浏览器看到会话上挂着流水线回合就会接着订阅。
        if (! empty($result['resume_stage'])) {
            try {
                $pipeline->start($session->refresh(), $this->userId);
            } catch (Throwable $e) {
                Log::warning('ai.chat.resume_pipeline_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * @return array<string, mixed>  ChatService 那一套返回
     */
    private function run(TurnStream $turn, AiGenSession $session, ChatService $chat, ProposalService $proposals): array
    {
        $result = match ($this->action) {
            self::ACTION_ANSWER => $this->answer($turn, $session, $proposals),
            self::ACTION_REFINE => $this->refine($turn, $session, $proposals),
            default => $this->chat($turn, $session, $chat, $proposals),
        };

        $kind = (string) ($result['kind'] ?? '');

        $turn->statusDone('chat', TurnNarrator::chatDoneStatus($kind));
        $proposal = $result['proposal'] ?? null;

        if ($kind === 'action' && is_numeric($result['action_id'] ?? null)) {
            // 待确认操作（B3）：前端据此摆「确认执行」卡
            $turn->card('action', ['action_id' => (int) $result['action_id']]);
        } else {
            // 'kind' 键被卡片类型占着，所以这一轮的结果类型另外走 turn.done 的 payload
            $turn->card('chat', ['kind' => $kind, 'proposal_id' => $proposal instanceof AiGenProposal ? $proposal->id : null]);
        }
        $turn->finish([
            'result' => 'chat',
            'kind' => $kind,
            'needs_clarification' => (bool) ($result['needs_clarification'] ?? false),
            'resume_stage' => $result['resume_stage'] ?? null,
            'blueprint_id' => $result['blueprint_id'] ?? null,
            'version' => $result['version'] ?? null,
            'action_id' => $result['action_id'] ?? null,
            'rejected' => array_values(array_map(
                static fn ($r): string => is_array($r) ? (string) ($r['message'] ?? '') : (string) $r,
                is_array($result['rejected'] ?? null) ? $result['rejected'] : [],
            )),
        ]);

        return $result;
    }

    private function chat(TurnStream $turn, AiGenSession $session, ChatService $chat, ProposalService $proposals): array
    {
        $turn->thinking(TurnNarrator::chatReceived($this->text));
        app(AttachmentWaiter::class)->wait($turn, (int) $session->company_id, (int) $session->id, (int) $turn->meta('user_message_id'));
        $turn->status('chat', TurnNarrator::ANALYZING_INSTRUCTION);
        $this->inviteExpertsForProposal($turn, $session, $proposals);

        return $chat->chat($session, $this->text, $this->selection, $this->userId);
    }

    /**
     * 桌上摆着方案时说「再把安全生产加进来」，先把对应的专家请进来，改方案时才有他的蓝本可用。
     *
     * 没有待定方案时由 ChatService 判出真实意图后自己请，这里不重复。有待定方案的那条路不判意图，
     * 所以先用不调模型的规则挡掉规则、数据、记忆和纯提问；剩下的由 expandFor 按专家关键词再筛一遍，
     * 沾边才会调一次模型。失败只是这次没加人，不影响本回合。
     */
    private function inviteExpertsForProposal(TurnStream $turn, AiGenSession $session, ProposalService $proposals): void
    {
        try {
            if ($proposals->pending($session) === null || ! $this->mayChangeStructure($session)) {
                return;
            }

            $added = app(SessionExpert::class)->expandFor($session, $this->text);

            if ($added !== []) {
                $turn->thinking(TurnNarrator::expertsInvited(array_column($added, 'name')));
            }
        } catch (Throwable $e) {
            Log::warning('ai.chat.invite_experts_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    private function mayChangeStructure(AiGenSession $session): bool
    {
        $intent = app(IntentRouter::class)->byRules([
            'instruction' => $this->text,
            'selection' => $this->selection,
            'published' => app(PublishedForms::class)->published($session),
        ]);

        if ($intent->isAction()) {
            return false;
        }

        // 「能不能把隐患排查也加进来？」是请求，不是提问
        return ! $intent->is(Intent::QUESTION)
            || preg_match('/(能不能|可不可以|能否|可以|帮我|麻烦).{0,30}(加|增|补|建|纳入|整合|管起来)/u', $this->text) === 1;
    }

    private function answer(TurnStream $turn, AiGenSession $session, ProposalService $proposals): array
    {
        $target = $this->proposal($session);

        $turn->thinking(TurnNarrator::proposalAnswered(count($this->answers)));
        $turn->status('chat', '正在按您的选择调整方案');

        $next = $proposals->answer($target, $this->answers, $this->userId);

        return $this->proposalPayload($next, 'answer_proposal');
    }

    private function refine(TurnStream $turn, AiGenSession $session, ProposalService $proposals): array
    {
        $target = $this->proposal($session);

        $turn->thinking(TurnNarrator::proposalRefined($this->text));
        $turn->status('chat', '正在按您的意见改进方案');

        $next = $proposals->refine($target, $this->text, $this->userId);

        return $this->proposalPayload($next, 'refine_proposal');
    }

    private function proposal(AiGenSession $session): AiGenProposal
    {
        $proposal = AiGenProposal::query()->where('session_id', $session->id)->find((int) $this->proposalId);

        if ($proposal === null) {
            throw new \RuntimeException('方案不存在或已被处理。');
        }

        return $proposal;
    }

    /** @return array<string, mixed> */
    private function proposalPayload(AiGenProposal $proposal, string $intent): array
    {
        return [
            'kind' => 'proposal',
            'intent' => ['kind' => $intent, 'source' => 'rules'],
            'reply' => (string) ($proposal->analysis_json['analysis'] ?? ''),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $proposal,
        ];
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

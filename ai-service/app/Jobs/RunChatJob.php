<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Actions\Data\PublishedForms;
use App\Domain\Attachments\AttachmentWaiter;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\NothingDoable;
use App\Domain\Generation\Chat\OutlineEdit;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\Publishing\PublishChat;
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

    /**
     * 处理会失效项（契约 43 · 5.3）：服务端按模板拼的那句话直接走改进方案，不经过意图判断、不会被当成「同意」；
     * 失败或没出新版时撤掉这次选择，用户可以重选（越权复查 P-3）
     */
    public const ACTION_RESOLVE = 'resolve';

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
        public readonly string $resolveItem = '',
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
            // 复测 F11（会话 65）：先查会话 token 上限，再调任何模型（折叠、路由、请专家都在后面）——超了的回合一个点都不扣
            // E3：问发布状态不调模型，额度用完也要能答
            $free = $this->action === self::ACTION_CHAT && PublishChat::asks($session, $this->text) !== null;
            $budget = $free ? ['status' => 'ok'] : app(\App\Domain\Generation\SessionService::class)->turnBudget($session);
            // 用户选的模型 / 深度思考只在这一次任务里生效，跑完还原（worker 常驻）
            $result = TurnContext::run($turn, function (TurnStream $turn) use ($session, $chat, $proposals, $budget): array {
                if ($budget['status'] === 'exhausted') {
                    throw new \App\Domain\Generation\Exceptions\StageConflictException($budget['message'], 429);
                }
                if ($budget['status'] === 'opened') {
                    $turn->status('budget', $budget['message'], 'done');
                }

                return ModelScope::run(
                    $session->prefs_json,
                    fn (): array => $this->run($turn, $session->refresh(), $chat, $proposals),
                );
            });
        } catch (Throwable $e) {
            Log::warning('ai.chat.job_failed', [
                'session_id' => $session->id,
                'action' => $this->action,
                'error' => $e->getMessage(),
            ]);
            // 复测 F15（HK15 · S-A3）：意外出错时客户以前只看到「检查修改完成」、没有任何回复（点数照扣）。
            // 现在一定留一条看得见的回复；会话额度用完这类本来就带给客户的话的（StageConflictException）不重复说
            if (! $e instanceof \App\Domain\Generation\Exceptions\StageConflictException) {
                self::sayFailed($session);
            }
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

    public const FAILED_REPLY = '刚才这一步处理时出错了，没有完成，也没能给出回复（不是您的说法有问题）。可以把刚才的话再发一次；还不行的话，换个说法或分两句说。';

    /** 出错回合给客户的一句话（写进对话，刷新后也在） */
    public static function sayFailed(AiGenSession $session): void
    {
        try {
            app(\App\Domain\Generation\SessionService::class)->recordMessage($session->refresh(), $session->stage, 'system', self::FAILED_REPLY);
        } catch (Throwable $e) {
            Log::warning('ai.chat.failed_reply_not_recorded', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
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
            self::ACTION_RESOLVE => $this->resolve($turn, $session, $proposals),
            default => $this->chat($turn, $session, $chat, $proposals),
        };

        $kind = (string) ($result['kind'] ?? '');

        // 同是 clarify / question，「做不到」「认账」「撤回」的状态行各有说法（ChatService 给 status_hint）
        $turn->statusDone('chat', TurnNarrator::chatDoneStatus($kind, (string) ($result['status_hint'] ?? '')));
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
            // 契约 43 · 5.1：带 code，前端靠它认出 plan.*（message 仍是给人看的原因）；被拦时跳哪张单据、新原型哈希放顶层
            'rejected' => array_values(array_map(
                static fn ($r): array => is_array($r)
                    ? ['code' => (string) ($r['code'] ?? ''), 'message' => (string) ($r['message'] ?? '')]
                    : ['code' => '', 'message' => (string) $r],
                is_array($result['rejected'] ?? null) ? $result['rejected'] : [],
            )),
            'focus_form' => $result['focus_form'] ?? null,
            'preview_hash' => $result['preview_hash'] ?? null,
        ]);

        return $result;
    }

    private function chat(TurnStream $turn, AiGenSession $session, ChatService $chat, ProposalService $proposals): array
    {
        // E3：说的是发布这件事：程序直接答，不摆「我需要分析…」、不等附件、不请专家
        if (PublishChat::asks($session, $this->text) !== null) {
            $turn->status('chat', '正在查看发布状态');

            return $chat->chat($session, $this->text, $this->selection, $this->userId);
        }

        // F3：目录阶段（还没生成）只排目录。增删改名不调模型，只出一行进度；其它话也不开深度思考
        if (OutlineEdit::stageFits($session, $outlineBp = app(BlueprintRepository::class)->latest($session))) {
            if ($proposals->pending($session) === null && OutlineEdit::parse($this->text, $outlineBp) !== null) {
                $turn->status('chat', OutlineEdit::STATUS);

                return $chat->chat($session, $this->text, $this->selection, $this->userId);
            }

            // F4（HK4 N3）：目录阶段不开深度思考，也就不摆思考块：不出「客户提出了…我需要分析…」那句模板，
            // 模型写在结果开头的那段（多是「他是想把…我直接删掉就行」的自语）也不放，只留状态行
            $turn->quietModelThinking();

            return ModelScope::withoutDeepThink(fn (): array => $this->chatRouted($turn, $session, $chat, $proposals, false));
        }

        return $this->chatRouted($turn, $session, $chat, $proposals);
    }

    private function chatRouted(TurnStream $turn, AiGenSession $session, ChatService $chat, ProposalService $proposals, bool $narrate = true): array
    {
        // F5（HK5 H2）：没开深度思考（含没选过的老会话）时不摆「客户提出了…我需要分析…」这句模板（目录阶段已经不摆了，修改阶段同一套）
        if ($narrate && ModelScope::deepThink() === true) {
            $turn->thinking(TurnNarrator::chatReceived($this->text));
        }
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

        if (ModelScope::deepThink() === true) {
            $turn->thinking(TurnNarrator::proposalAnswered(count($this->answers)));
        }
        $turn->status('chat', '正在按您的选择调整方案');

        try {
            $next = $proposals->answer($target, $this->answers, $this->userId);
        } catch (NothingDoable $e) {
            // 模型照实说一处都改不了：回答已记下，原方案留在桌上（会话 35）
            Log::info('ai.chat.nothing_doable', ['session_id' => $session->id, 'intent' => 'answer_proposal']);

            return $e->payload('answer_proposal');
        }

        return $this->proposalPayload($next, 'answer_proposal');
    }

    private function refine(TurnStream $turn, AiGenSession $session, ProposalService $proposals): array
    {
        $target = $this->proposal($session);

        if (ModelScope::deepThink() === true) {
            $turn->thinking(TurnNarrator::proposalRefined($this->text));
        }
        $turn->status('chat', '正在按您的意见改进方案');

        try {
            $next = $proposals->refine($target, $this->text, $this->userId);
        } catch (NothingDoable $e) {
            Log::info('ai.chat.nothing_doable', ['session_id' => $session->id, 'intent' => 'refine_proposal']);

            return $e->payload('refine_proposal');
        }

        return $this->proposalPayload($next, 'refine_proposal');
    }

    private function resolve(TurnStream $turn, AiGenSession $session, ProposalService $proposals): array
    {
        $target = $this->proposal($session);

        if (ModelScope::deepThink() === true) {
            $turn->thinking(TurnNarrator::proposalRefined($this->text));
        }
        $turn->status('chat', '正在按您的选择改进方案');

        try {
            $next = $proposals->refine($target, $this->text, $this->userId);
        } catch (NothingDoable $e) {
            $this->forgetResolution($session);
            Log::info('ai.chat.nothing_doable', ['session_id' => $session->id, 'intent' => 'resolve_plan_item']);

            return $e->payload('resolve_plan_item');
        } catch (Throwable $e) {
            $this->forgetResolution($session);

            throw $e;
        }

        return $this->proposalPayload($next, 'resolve_plan_item');
    }

    private function forgetResolution(AiGenSession $session): void
    {
        if ($this->action !== self::ACTION_RESOLVE || $this->resolveItem === '' || $this->proposalId === null) {
            return;
        }
        $proposal = AiGenProposal::query()->where('session_id', $session->id)->find((int) $this->proposalId);
        if ($proposal !== null) {
            app(\App\Domain\Generation\Plan\PlanService::class)->forgetResolution($session, $proposal, $this->resolveItem);
        }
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

        // 超时被判失败：处理会失效项的那次选择也撤掉，可以重选
        try {
            $this->forgetResolution($session);
        } catch (Throwable) {
        }
        TurnStream::resume($session)?->fail($e?->getMessage() ?? '后台任务异常退出');
        // 复测 F15（HK15 · S-A3）：超时 / 进程退出也给客户留一句看得见的话
        self::sayFailed($session);
        RunOutlineJob::releaseSession($session, $e ?? new \RuntimeException('后台任务异常退出'));
    }
}

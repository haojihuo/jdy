<?php

namespace App\Http\Controllers;

use App\Domain\Expert\PlainReply;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Plan\PlanService;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\StudioSender;
use App\Domain\Generation\Turn\TurnStream;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Concerns\StartsTurns;
use App\Http\Middleware\PlanGate;
use App\Http\Presenters\GenerationPresenter;
use App\Jobs\RunChatJob;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 工作台对话的统一入口，以及方案卡片上的几个按钮。
 *
 * POST /sessions/{id}/chat                      { text?, attachment_ids?, selection?, model?, deep_think?, client_id? }（契约 30 · 2.2）
 * GET  /sessions/{id}/proposals/pending
 * POST /sessions/{id}/proposals/{pid}/answer    { answers: {qid: 选项} }
 * POST /sessions/{id}/proposals/{pid}/refine    { text, form_key? }（契约 43 · 5.2：form_key 是原型里的单据页签）
 * POST /sessions/{id}/proposals/{pid}/accept    { preview_hash? }（契约 43 · 5.1：PlanGuard 先拦）
 * POST /sessions/{id}/proposals/{pid}/reject
 *
 * 返回里的 kind 告诉前端这一轮发生了什么：edit（已直接改，看 resume_stage 决定要不要推流水线）、
 * proposal（出了方案卡片，等用户决定）、question / clarify（只是一句话）、accepted（方案已执行）。
 */
class ChatController extends Controller
{
    use ResolvesRequestContext, StartsTurns;

    private const SELECTION_RULES = [
        'selection' => ['sometimes', 'nullable', 'array'],
        'selection.kind' => ['sometimes', 'string', 'in:field,flow_node,flow_branch,column,print,data_flow'],
        'selection.formKey' => ['sometimes', 'nullable', 'string', 'max:64'],
        'selection.flowCode' => ['sometimes', 'nullable', 'string', 'max:64'],
        'selection.ids' => ['sometimes', 'array'],
        'selection.ids.*' => ['string', 'max:128'],
    ];

    public function __construct(
        private readonly ChatService $chat,
        private readonly ProposalService $proposals,
        private readonly GenerationPresenter $presenter,
        private readonly SessionService $sessions,
        private readonly StudioSender $sender,
        private readonly PlanService $plans,
    ) {}

    public function chat(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'text' => ['required_without:attachment_ids', 'nullable', 'string', 'max:20000'],
            'attachment_ids' => ['sometimes', 'nullable', 'array', 'max:'.max(1, (int) config('ai_models.attachments.max_per_message', 10))],
            'attachment_ids.*' => ['integer', 'min:1', 'distinct'],
            'model' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9_-]{1,40}$/'],
            'deep_think' => ['sometimes', 'nullable', 'boolean'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            // 契约 43 · 2.1：发送时顺带纠正「直接改 / 先看方案」
            'edit_mode' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', EditMode::VALUES)],
        ] + self::SELECTION_RULES, [
            'text.required_without' => '请先写点什么，或者添加附件。',
            'text.max' => '一条消息最多 20000 个字，内容较长时请存成文件当附件发。',
            'attachment_ids.max' => '一条消息最多带 :max 个附件。',
        ]);

        $text = trim((string) ($data['text'] ?? ''));
        $attachmentIds = array_map('intval', array_values($data['attachment_ids'] ?? []));
        $selection = is_array($data['selection'] ?? null) ? $data['selection'] : [];
        $userId = $this->userId($request);

        if ($text === '' && $attachmentIds === []) {
            throw ValidationException::withMessages(['text' => '请先写点什么，或者添加附件。']);
        }

        if (($data['edit_mode'] ?? null) !== null) {
            EditMode::remember($model, (string) $data['edit_mode']);
        }

        // 同步模式只留给老用法；空白会话、带附件的发送一定走后台回合
        if ($this->wantsTurn($request, $model) || $attachmentIds !== [] || $model->isBlank()) {
            return $this->send($request, $model, $userId, $text, $selection, $attachmentIds, $data);
        }

        $mark = $this->lastMessageId($model);
        $result = $this->chat->chat($model, $text, $selection, $userId);
        $this->tagSince($model, $mark);

        return $this->respond($model, $result);
    }

    /** @param  array<string, mixed>  $data */
    private function send(Request $request, AiGenSession $model, ?int $userId, string $text, array $selection, array $attachmentIds, array $data): JsonResponse
    {
        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $sent = $this->sender->send(
            $model,
            $userId,
            $text,
            $selection,
            $attachmentIds,
            array_filter(['model' => $data['model'] ?? null, 'deep_think' => isset($data['deep_think']) ? (bool) $data['deep_think'] : null], static fn ($v): bool => $v !== null),
            $data['client_id'] ?? null,
        );

        // 没有真的开新回合（重复提交）：让 PlanGate 把这次的预占还掉
        if (! $sent['started']) {
            $request->attributes->set(PlanGate::NO_CHARGE, true);
        }

        $turn = TurnStream::present($model->refresh());

        // 重发的是更早的一条：它的回合已经结束、会话上挂的是后来的回合，别把别的回合当成它的
        if ($sent['replayed'] && $sent['turn_id'] !== null && ($turn['id'] ?? null) !== $sent['turn_id']) {
            $turn = ['id' => $sent['turn_id'], 'status' => TurnStream::DONE, 'alive' => false] + array_fill_keys(
                ['kind', 'stage', 'label'], '') + ['message' => null, 'started_at' => null, 'finished_at' => null, 'first_event_id' => 0, 'last_event_id' => 0];
        }

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'turn' => $turn,
                'started' => $sent['started'],
                'message' => $sent['message'] !== null ? $this->presenter->message($sent['message']->refresh()) : null,
            ],
        ], 202);
    }

    /**
     * 开一个对话回合：先把用户这句话落成消息（排在状态行 / 思考之前，浏览器也能
     * 立刻画出来），再派任务、回 202。worker 里业务服务会复用这条消息，不会记两遍。
     *
     * @param  array<string, mixed>  $selection
     * @param  array<string, string>  $answers
     */
    private function startChatTurn(
        AiGenSession $model,
        ?int $userId,
        string $action,
        string $text,
        array $selection,
        ?AiGenProposal $proposal = null,
        array $answers = [],
    ): JsonResponse {
        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $label = match ($action) {
            RunChatJob::ACTION_ANSWER => '正在按您的选择调整方案',
            RunChatJob::ACTION_REFINE => '正在按您的意见改进方案',
            default => '正在理解您的要求',
        };

        $started = $this->startTurn($model, 'chat', $label, function (AiGenSession $session, string $turnId) use ($userId, $action, $text, $selection, $proposal, $answers): void {
            if ($text !== '') {
                // 开回合之后再落消息：消息 id 要挂到回合元信息上
                $message = $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
                $turn = $session->turn_json;
                $turn['meta']['user_message_id'] = $message->id;
                $turn['meta']['edit_mode'] = EditMode::tag($session);
                $session->forceFill(['turn_json' => $turn])->save();
            } else {
                $turn = $session->turn_json;
                $turn['meta']['edit_mode'] = EditMode::tag($session);
                $session->forceFill(['turn_json' => $turn])->save();
            }

            RunChatJob::dispatch($session->id, $userId, $action, $text, $selection, $proposal?->id, $answers);
        });

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'turn' => $started['turn'],
                'started' => $started['started'],
            ],
        ], 202);
    }

    public function pending(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $pending = $this->proposals->pending($model);

        return response()->json(['data' => $pending ? $this->presenter->proposal($pending) : null]);
    }

    public function answer(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $data = $request->validate([
            'answers' => ['required', 'array', 'min:1'],
            'answers.*' => ['string', 'max:500'],
        ]);

        if ($this->wantsTurn($request, $model)) {
            return $this->startChatTurn($model, $this->userId($request), RunChatJob::ACTION_ANSWER, '', [], $target, $data['answers']);
        }

        $next = $this->proposals->answer($target, $data['answers'], $this->userId($request));

        return $this->respond($model, [
            'kind' => 'proposal',
            'intent' => ['kind' => 'answer_proposal', 'source' => 'rules'],
            'reply' => PlainReply::rewrite((string) ($next->analysis_json['analysis'] ?? ''), (string) $next->instruction)['text'],
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $next,
        ]);
    }

    public function refine(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $data = $request->validate([
            'text' => ['required', 'string', 'min:1', 'max:4000'],
            'form_key' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);
        $text = trim($data['text']);

        // 契约 43 · 5.2：在原型某张单据的页签里点「我还要改」。拼接在服务端做，前端只传 key
        if (($data['form_key'] ?? null) !== null && $data['form_key'] !== '') {
            $name = $this->plans->formName($model, $target, (string) $data['form_key']);
            if ($name === null) {
                throw ValidationException::withMessages(['form_key' => '这张单据不在这版方案里，请刷新原型后再说。']);
            }
            $text = '（说的是『'.$name.'』）'.$text;
        }

        if ($this->wantsTurn($request, $model)) {
            return $this->startChatTurn($model, $this->userId($request), RunChatJob::ACTION_REFINE, $text, [], $target);
        }

        $next = $this->proposals->refine($target, $text, $this->userId($request));

        return $this->respond($model, [
            'kind' => 'proposal',
            'intent' => ['kind' => 'refine_proposal', 'source' => 'rules'],
            'reply' => PlainReply::rewrite((string) ($next->analysis_json['analysis'] ?? ''), (string) $next->instruction)['text'],
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $next,
        ]);
    }

    public function accept(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);
        $data = $request->validate(['preview_hash' => ['sometimes', 'nullable', 'string', 'max:64']]);

        // 契约 43 · 5.1：PlanGuard 在 ProposalService::accept 里拦（D3-3），对账和标 confirmed 也在里面（D3-4）；
        // 被拦时 acceptedPayload 带出 focus_form / preview_hash 到回应顶层
        $mark = $this->lastMessageId($model);
        $result = $this->proposals->accept($target, $this->userId($request), $data['preview_hash'] ?? null);
        $this->tagSince($model, $mark);
        // F5（HK5 H4）：目录阶段点方案卡「同意」后，会话和口头改目录一样回到「等确认目录」
        $this->chat->keepAwaitingOutline($model);

        return $this->respond($model, $this->chat->acceptedPayload($result));
    }

    public function reject(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $mark = $this->lastMessageId($model);
        $rejected = $this->proposals->reject($target);
        $this->tagSince($model, $mark);

        return $this->respond($model, [
            'kind' => 'rejected',
            'intent' => ['kind' => 'reject_proposal', 'source' => 'rules'],
            'reply' => '好的，这版方案先放下。想改什么随时说。',
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $rejected,
        ]);
    }

    private function findProposal(AiGenSession $session, int $id): AiGenProposal
    {
        // 跨会话、不存在一律 404 PLAN_NOT_FOUND（契约 43 · 4.1）
        return PlanController::findProposal($session, $id);
    }

    private function lastMessageId(AiGenSession $session): int
    {
        return (int) AiGenMessage::query()->where('session_id', $session->id)->max('id');
    }

    /** 同步接口没有回合：这次请求里 AI 落的消息补写 edit_mode（契约 43 · 2.1） */
    private function tagSince(AiGenSession $session, int $after): void
    {
        $mode = EditMode::tag($session->refresh());
        if ($mode === null) {
            return;
        }
        AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('id', '>', $after)
            ->where('role', '!=', 'user')
            ->whereNull('edit_mode')
            ->update(['edit_mode' => $mode]);
    }

    private function respond(AiGenSession $session, array $result): JsonResponse
    {
        $proposal = $result['proposal'] ?? null;

        return response()->json([
            'data' => [
                'kind' => $result['kind'],
                'intent' => $result['intent'] ?? null,
                'session' => $this->presenter->session($session->refresh()),
                'reply' => $result['reply'],
                'ops' => $result['ops'],
                'notes' => $result['notes'],
                'needs_clarification' => $result['needs_clarification'],
                'resume_stage' => $result['resume_stage'],
                'blueprint_id' => $result['blueprint_id'],
                'version' => $result['version'],
                'proposal' => $proposal instanceof AiGenProposal ? $this->presenter->proposal($proposal) : null,
                'rejected' => $result['rejected'] ?? [],
                'action_id' => $result['action_id'] ?? null,
                // 契约 43 · 5.1：plan.invalid_pending 时跳到哪张单据；plan.stale 时新的原型哈希
                'focus_form' => $result['focus_form'] ?? null,
                'preview_hash' => $result['preview_hash'] ?? null,
            ],
        ]);
    }
}

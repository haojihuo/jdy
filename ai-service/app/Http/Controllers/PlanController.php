<?php

namespace App\Http\Controllers;

use App\Domain\Expert\PlainReply;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Plan\EditMode;
use App\Domain\Generation\Plan\PlanService;
use App\Domain\Generation\SessionService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Concerns\StartsTurns;
use App\Http\Presenters\GenerationPresenter;
use App\Jobs\RunChatJob;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * 计划模式（契约 43 · 4、5）：原型数据、数据条数、记住模式、处理会失效项。
 *
 * GET  /sessions/{s}/proposals/{p}/preview   原型数据（不连网）
 * GET  /sessions/{s}/proposals/{p}/impact    数据条数 + 平台读回（连网，60 秒缓存）
 * PUT  /sessions/{s}/edit-mode               { mode: direct|plan }
 * POST /sessions/{s}/proposals/{p}/resolve   { item_id, choice }（出下一版，走 refine 回合）
 *
 * 校验顺序（4.1）：中间件（AI 角色 / 绑定会话）→ 会话按公司（跨公司 404 SESSION_NOT_FOUND）
 * → 方案按会话（跨会话 404 PLAN_NOT_FOUND）→ 计划按 公司+会话+方案 三个条件。
 */
class PlanController extends Controller
{
    use ResolvesRequestContext, StartsTurns;

    /** resolve 只收这几个字段 */
    private const RESOLVE_FIELDS = ['item_id', 'choice', 'sync'];

    public function __construct(
        private readonly PlanService $plans,
        private readonly ProposalService $proposals,
        private readonly SessionService $sessions,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function preview(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = self::findProposal($model, $proposal);
        $out = $this->plans->preview($model, $target);
        if ($out === null) {
            throw self::notFound();
        }

        return response()->json(['data' => $out['data']]);
    }

    public function impact(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = self::findProposal($model, $proposal);
        $out = $this->plans->impact($model, $target, $this->userId($request));
        if ($out === null) {
            throw self::notFound();
        }

        return response()->json(['data' => $out]);
    }

    public function editMode(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $data = $request->validate(['mode' => ['required', 'string', 'in:'.implode(',', EditMode::VALUES)]]);
        EditMode::remember($model, $data['mode']);

        return response()->json(['data' => ['edit_mode' => EditMode::describe($model)]]);
    }

    public function resolve(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = self::findProposal($model, $proposal);
        $data = $request->validate([
            'item_id' => ['required', 'string', 'max:64'],
            'choice' => ['required', 'string', 'max:16'],
        ]);
        // 白名单：只收 item_id、choice（和走不走回合的 sync）。话由服务端按模板拼，
        // instruction / text 这类多余字段一律 422（契约 43 · S11；越权复查 P-3）
        $extra = array_diff(array_keys($request->all()), self::RESOLVE_FIELDS);
        if ($extra !== []) {
            $field = (string) reset($extra);
            throw ValidationException::withMessages([$field => '处理会失效项只能选给出的办法，不能附带别的内容。']);
        }
        if (! $target->isPending()) {
            throw new StageConflictException('这份方案已经处理过了，请看最新的那份。', 409);
        }
        $userId = $this->userId($request);
        $sentence = $this->plans->resolveSentence($model, $target, $data['item_id'], $data['choice']);
        if ($sentence === null) {
            throw ValidationException::withMessages(['item_id' => '这一项不能这样处理，请刷新原型后再选。']);
        }
        Log::info('ai.plan.resolve', ['session_id' => $model->id, 'proposal_id' => $target->id, 'choice' => $data['choice']]);

        if ($this->wantsTurn($request, $model)) {
            return $this->startResolve($model, $userId, $sentence, $target, $data['item_id'], $data['choice']);
        }

        // 不走回合：先记下选择，改进失败就撤掉，可以重选
        $this->plans->recordResolution($model, $target, $data['item_id'], $data['choice'], $userId);
        try {
            $next = $this->proposals->refine($target, $sentence, $userId);
        } catch (\Throwable $e) {
            $this->plans->forgetResolution($model, $target, $data['item_id']);

            throw $e;
        }

        return response()->json(['data' => [
            'kind' => 'proposal',
            'intent' => ['kind' => 'resolve_plan_item', 'source' => 'rules'],
            'session' => $this->presenter->session($model->refresh()),
            'reply' => PlainReply::rewrite((string) ($next->analysis_json['analysis'] ?? ''), (string) $next->instruction)['text'],
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $this->presenter->proposal($next),
            'rejected' => [],
            'action_id' => null,
        ]]);
    }

    /**
     * 和 ChatController::startChatTurn 的 refine 分支同一套：先落这句话，再派 RunChatJob（专门的 resolve 动作，不判意图）。
     * 回合真开起来才记下选择；已有回合在跑 → 409，选择不记（越权复查 P-3）。
     */
    private function startResolve(AiGenSession $model, ?int $userId, string $text, AiGenProposal $proposal, string $itemId, string $choice): JsonResponse
    {
        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }
        $started = $this->startTurn($model, 'chat', '正在按您的选择改进方案', function (AiGenSession $session, string $turnId) use ($userId, $text, $proposal, $itemId, $choice): void {
            $this->plans->recordResolution($session, $proposal, $itemId, $choice, $userId);
            $message = $this->sessions->recordUserSay($session, $session->stage, $text, []);
            $turn = $session->turn_json;
            $turn['meta']['user_message_id'] = $message->id;
            $turn['meta']['edit_mode'] = EditMode::tag($session);
            $session->forceFill(['turn_json' => $turn])->save();
            RunChatJob::dispatch($session->id, $userId, RunChatJob::ACTION_RESOLVE, $text, [], $proposal->id, [], $itemId);
        });
        if (! $started['started']) {
            throw new StageConflictException('上一步还在处理中，等它结束再选。', 409);
        }

        return response()->json(['data' => [
            'session' => $this->presenter->session($model->refresh()),
            'turn' => $started['turn'],
            'started' => $started['started'],
        ]], 202);
    }

    /** 方案按会话找；跨会话、不存在一律 404 PLAN_NOT_FOUND */
    public static function findProposal(AiGenSession $session, int $id): AiGenProposal
    {
        $proposal = AiGenProposal::query()->where('session_id', $session->id)->whereKey($id)->first();
        if ($proposal === null) {
            throw self::notFound();
        }

        return $proposal;
    }

    public static function notFound(): HttpResponseException
    {
        return new HttpResponseException(response()->json(['code' => 'PLAN_NOT_FOUND', 'message' => '方案不存在。'], 404));
    }
}

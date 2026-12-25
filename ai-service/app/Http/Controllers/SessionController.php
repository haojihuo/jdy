<?php

namespace App\Http\Controllers;

use App\Domain\CubeBuild\BoundSession;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;

/**
 * 生成会话的增删查与阶段推进（确认 / 回退）。
 *
 * 阶段内部的「生成」动作各由自己的控制器负责，这里只管会话生命周期。
 */
class SessionController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
        private readonly ModelGateway $deepseek,
        private readonly SessionExpert $sessionExpert,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string'],
            'mode' => ['sometimes', 'string', 'in:wizard,studio'],
            // 逗号分隔，供工作台一次拉出「所有未发布的草稿」
            'phase' => ['sometimes', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $phases = $this->parsePhases($data['phase'] ?? null);

        $paginator = AiGenSession::query()
            ->where('company_id', $this->companyId($request))
            ->when(
                isset($data['status']) && SessionStatus::tryFrom($data['status']) !== null,
                fn ($q) => $q->where('status', $data['status']),
            )
            ->when(isset($data['mode']), fn ($q) => $q->where('mode', $data['mode']))
            ->when($phases !== [], fn ($q) => $q->whereIn('phase', $phases))
            // 同事用 AI 鼠标搭的系统对应的会话不列给别人（S11-1）
            ->tap(fn ($q) => BoundSession::filterList($q, $this->companyId($request), $this->userId($request)))
            // R1：会话只给创建人（含企业超管也只看自己的），见 SessionOwner
            ->tap(fn ($q) => \App\Http\Support\SessionOwner::scope($q, $this->userId($request)))
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => array_map(
                fn ($s): array => $this->presenter->sessionSummary($s),
                $paginator->items(),
            ),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /** @return array<int, string> */
    private function parsePhases(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $phases = [];

        foreach (explode(',', $raw) as $candidate) {
            $phase = SessionPhase::tryFrom(trim($candidate));

            if ($phase !== null) {
                $phases[] = $phase->value;
            }
        }

        return array_values(array_unique($phases));
    }

    public function store(Request $request): JsonResponse
    {
        // Key 没配就别让用户建会话了，否则第一步生成才报错，白填一遍需求
        if (! $this->deepseek->isConfigured()) {
            return ApiError::json('DEEPSEEK_NOT_CONFIGURED', 'ai.deepseek_not_configured', 503);
        }

        // 先进工作台再说需求：不要 intent_text，不匹配专家（首句话发出去时再匹配）
        if ($request->boolean('blank')) {
            // expert=auto：给回上次没用过的那个时，把当时选的专家改回自动挑；open_id：这次打开的编号，连点两下只清一次
            $data = $request->validate(['expert' => ['sometimes', 'required', 'in:auto'], 'open_id' => ['sometimes', 'nullable', 'string', 'max:64']]);
            $session = $this->sessions->createBlank($this->companyId($request), $this->userId($request), ($data['expert'] ?? null) === 'auto', $data['open_id'] ?? null);

            return response()->json(
                ['data' => $this->presenter->session($session->refresh())],
                $session->wasRecentlyCreated ? 201 : 200,
            );
        }

        $data = $request->validate([
            'intent_text' => ['required', 'string', 'min:4', 'max:2000'],
            // 不传即 wizard：老向导的请求体里没有这两个键，行为一字不变
            'mode' => ['sometimes', 'string', 'in:wizard,studio'],
            'system_name' => ['sometimes', 'nullable', 'string', 'max:50'],
            // 手选专家。传了就不再跑意图路由，传 null 表示明确要通用生成
            'expert_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $session = $this->sessions->create(
            $this->companyId($request),
            $this->userId($request),
            trim($data['intent_text']),
            SessionMode::from($data['mode'] ?? SessionMode::Wizard->value),
            $data['system_name'] ?? null,
        );

        if ($session->isStudio()) {
            // 同步跑而不是丢后台：澄清的第一个问题就得用专家的问题库来出，
            // 这时候还不知道是谁，那一轮就只能按通用的问，等于白问一轮
            $session = array_key_exists('expert_id', $data)
                ? $this->sessionExpert->choose($session, $data['expert_id'])
                : $this->sessionExpert->autoRoute($session);
        }

        return response()->json(['data' => $this->presenter->session($session)], 201);
    }

    /** 改系统名。改过之后 AI 起名不再覆盖 */
    public function rename(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        // 去掉看不见的字符（换行、零宽、方向控制）再判长度
        $name = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', '', (string) $request->input('name', '')) ?? '');
        validator(['name' => $name], ['name' => ['required', 'string', 'min:1', 'max:50']], [
            'name.required' => '系统名称不能为空。',
            'name.max' => '系统名称最多 50 个字。',
        ])->validate();

        return response()->json(['data' => $this->presenter->session($this->sessions->rename($model, $name))]);
    }

    /**
     * 换专家（或明确改走通用生成）。
     *
     * 只在目录确认之前可用，之后整棵树都长在当前这套模块上了。
     */
    public function chooseExpert(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'expert_id' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->presenter->session($this->sessionExpert->choose($model, $data['expert_id'])),
        ]);
    }

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $latest = $this->blueprints->latestRecord($model);

        return response()->json([
            'data' => $this->presenter->session($model) + [
                'latest_blueprint' => $this->presenter->blueprintRecord($latest),
            ],
        ]);
    }

    public function destroy(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        // 软删除保留蓝图与消息，方便事后复盘一次失败的生成
        $model->update(
            ['status' => SessionStatus::Abandoned->value]
            + ($model->isStudio() ? ['phase' => SessionPhase::Archived->value] : []),
        );
        $model->delete();
        \App\Domain\Context\Conversation\ConversationContext::forget(\App\Domain\Context\Conversation\ConversationContext::KIND_STUDIO, (int) $model->company_id, (int) $model->id);
        // 绑定了 AI 鼠标搭建的会话：连带解除绑定、停掉还在跑的搭建，并留痕（S11 第三轮）
        \App\Domain\CubeBuild\CubeAudit::releaseDeletedSession($request, (int) $model->company_id, (int) $model->id);

        return response()->json(['data' => ['id' => $model->id, 'deleted' => true]]);
    }

    public function messages(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'stage' => ['sometimes', 'string'],
            'role' => ['sometimes', 'string', 'in:user,assistant,system'],
        ]);

        $viewer = $this->userId($request);
        $messages = $model->messages()
            ->with('attachments')
            ->when(
                isset($data['stage']) && Stage::tryFrom($data['stage']) !== null,
                fn ($q) => $q->where('stage', $data['stage']),
            )
            ->when(isset($data['role']), fn ($q) => $q->where('role', $data['role']))
            // 只给对话内容。其余是发给模型的提示词和模型原始 JSON：会露出内部规则，一套大系统还有几 MB
            ->where('is_conversation', true)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $messages->map(fn ($m): array => $this->presenter->message($m, $viewer))->all(),
        ]);
    }

    public function versions(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => $this->blueprints->versions($model)
                ->map(fn ($v): array => $this->presenter->version($v))
                ->all(),
        ]);
    }

    public function version(Request $request, int $session, int $version): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = AiGenBlueprint::query()
            ->where('session_id', $model->id)
            ->whereKey($version)
            ->first();

        if ($record === null) {
            return ApiError::json('BLUEPRINT_NOT_FOUND', 'ai.blueprint_not_found', 404);
        }

        return response()->json(['data' => $this->presenter->blueprintRecord($record)]);
    }

    /** 确认当前阶段结果，推进到下一阶段 */
    public function confirm(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $updated = $this->sessions->confirmStage($model, $this->userId($request));

        return response()->json(['data' => $this->presenter->session($updated)]);
    }

    /** 回退到某个历史版本，把会话阶段一并拉回去 */
    public function revert(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'blueprint_id' => ['required', 'integer', 'min:1'],
        ]);

        // 只在本会话里找：别家会话的版本 id 和不存在的一样 404，不暴露它在不在（越权复查 P-6）
        $target = AiGenBlueprint::query()->where('session_id', $model->id)->whereKey($data['blueprint_id'])->first();

        if ($target === null) {
            return ApiError::json('BLUEPRINT_NOT_FOUND', 'ai.blueprint_not_found', 404);
        }

        $updated = $this->sessions->revertTo($model, $target, $this->userId($request));

        return response()->json([
            'data' => $this->presenter->session($updated) + [
                'latest_blueprint' => $this->presenter->blueprintRecord($this->blueprints->latestRecord($updated)),
            ],
        ]);
    }
}

<?php

namespace App\Domain\Actions\Http;

use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\ActionService;
use App\Domain\Actions\PendingAction;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 待确认操作（契约 30 · 2.5）。卡片只对提出的人可见；别人（包括同企业的管理员）查不到，也确认不了。
 */
class ActionsController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(private readonly ActionService $actions) {}

    public function index(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $data = $request->validate(['status' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', PendingAction::STATUSES)]]);

        return response()->json(['data' => array_map(
            static fn (PendingAction $a): array => $a->toView(),
            $this->actions->list($model, $this->userId($request), $data['status'] ?? null),
        )]);
    }

    public function show(Request $request, int $session, int $action): JsonResponse
    {
        $found = $this->actions->find($this->findSession($request, $session), $this->userId($request), $action);

        return $found === null ? $this->notFound() : response()->json(['data' => $found->toView()]);
    }

    /** 唯一的执行入口：只有人点「确认执行」会打到这里 */
    public function confirm(Request $request, int $session, int $action): JsonResponse
    {
        return $this->decide($request, $session, $action, true);
    }

    public function reject(Request $request, int $session, int $action): JsonResponse
    {
        return $this->decide($request, $session, $action, false);
    }

    private function decide(Request $request, int $session, int $id, bool $confirm): JsonResponse
    {
        $this->requireAiCapability($request, 'write', '当前账号只有查看权限，不能执行这个操作。');
        $model = $this->findSession($request, $session);
        $userId = $this->userId($request);
        $action = $this->actions->find($model, $userId, $id);
        if ($action === null) {
            return $this->notFound();
        }

        try {
            $action = $confirm ? $this->actions->confirm($model, $action, $userId) : $this->actions->reject($model, $action, $userId);
        } catch (ActionRefused $e) {
            return response()->json(['code' => 'AI_ACTION_CLOSED', 'message' => $e->getMessage(), 'data' => $action->refresh()->toView()], 409);
        }

        return response()->json(['data' => $action->toView()]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => '没有找到这个操作，或者它不是你提出的（只有提出的人能确认）。'], 404);
    }
}

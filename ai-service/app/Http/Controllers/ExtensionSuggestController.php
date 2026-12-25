<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Review\ExtensionSuggest;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 搭完系统后「可以加的扩展」。都不调模型、不扣点。
 *
 * POST /sessions/{id}/ext-suggest/accept   加上（key，试过发布后再带 tool_id）
 * POST /sessions/{id}/ext-suggest/dismiss  不用（key），这套系统不再问
 */
class ExtensionSuggestController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ExtensionSuggest $suggest,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function accept(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $key = $this->key($request);
        $toolId = $request->validate(['tool_id' => ['nullable', 'integer', 'min:1']])['tool_id'] ?? null;
        $role = $request->attributes->get('ai_role');
        $done = $this->suggest->accept($model, $key, $toolId === null ? null : (int) $toolId, $this->userId($request), is_string($role) ? $role : null);

        return $this->back($model->refresh(), $done);
    }

    public function dismiss(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $this->suggest->dismiss($model, $this->key($request));

        return $this->back($model);
    }

    private function key(Request $request): string
    {
        return $request->validate(['key' => ['required', 'string', 'regex:/^ext:[0-9a-f]{12}$/']])['key'];
    }

    private function back(AiGenSession $session, array $more = []): JsonResponse
    {
        $row = $this->presenter->session($session);

        return response()->json(['data' => $more + ['ext_suggest' => $row['ext_suggest'] ?? null, 'session' => $row]]);
    }
}

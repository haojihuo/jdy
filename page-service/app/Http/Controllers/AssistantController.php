<?php

namespace App\Http\Controllers;

use App\Models\Page;
use App\Page\Assistant\Assistant;
use App\Page\Assistant\AssistantError;
use App\Page\Query\AccessGate;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 页面助手的接口（约定见 docs/assistant-api.md）。都是马上回的，干活在后台进程里（page:assist-work）。
 *
 * 每个接口先过三关：页面是本企业的（别的企业的页面查不到，404）→ 调用的人有这个页面的设计权限（403）
 * → 这家企业开了页面助手（state 回 enabled:false，别的接口 403）。
 */
class AssistantController extends Controller
{
    public function __construct(
        private readonly AccessGate $gate,
        private readonly Assistant $assistant,
    ) {}

    /** GET /pages/{id}/assistant/state */
    public function state(Request $request, int $id): JsonResponse
    {
        return $this->with($request, $id, false, fn (Page $page): array => $this->assistant->state($page, $this->userId($request)));
    }

    /** GET /pages/{id}/assistant/thread?after= */
    public function thread(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['after' => ['sometimes', 'nullable', 'integer', 'min:0']]);

        return $this->with($request, $id, true, fn (Page $page): array => $this->assistant->thread($page, (int) ($data['after'] ?? 0)));
    }

    /** POST /pages/{id}/assistant/messages {text} */
    public function send(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:'.(int) config('assistant.max_message_chars')]]);
        if (trim($data['text']) === '') {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '说点什么吧。', 'errors' => ['text' => ['不能是空的']]], 422);
        }

        return $this->with($request, $id, true, fn (Page $page): array => $this->assistant->send($page, $this->userId($request), $data['text']), 202);
    }

    /** POST /pages/{id}/assistant/answers {question_id, option_id?, text?} */
    public function answer(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'string', 'max:40'],
            'option_id' => ['sometimes', 'nullable', 'string', 'max:20'],
            'text' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->with($request, $id, true, fn (Page $page): array => $this->assistant->answer($page, $data['question_id'], $data['option_id'] ?? null, $data['text'] ?? null));
    }

    /** POST /pages/{id}/assistant/plan {plan_id, decision: accept|revise, feedback?} */
    public function plan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'string', 'max:40'],
            'decision' => ['required', 'string', 'in:accept,revise'],
            'feedback' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->with($request, $id, true, fn (Page $page): array => $this->assistant->decide($page, $data['plan_id'], $data['decision'], $data['feedback'] ?? null));
    }

    /** POST /pages/{id}/assistant/stop */
    public function stop(Request $request, int $id): JsonResponse
    {
        return $this->with($request, $id, true, fn (Page $page): array => $this->assistant->stop($page));
    }

    /** POST /pages/{id}/assistant/reset */
    public function reset(Request $request, int $id): JsonResponse
    {
        return $this->with($request, $id, true, fn (Page $page): array => $this->assistant->reset($page));
    }

    /** GET /pages/{id}/assistant/shots/{sid} 截图（JSON 里带 base64，网关只转 JSON） */
    public function shot(Request $request, int $id, int $sid): JsonResponse
    {
        return $this->with($request, $id, true, function (Page $page) use ($sid): array|JsonResponse {
            return $this->assistant->shot($page, $sid)
                ?? response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '这张截图已经不在了'], 404);
        });
    }

    // ------------------------------------------------------------------

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id');
    }

    /**
     * @param  bool  $mustBeEnabled  这家企业没开助手时：true 回 403，false 照常往下走（state 自己回 enabled:false）
     * @param  Closure(Page): (array<string, mixed>|JsonResponse)  $do
     */
    private function with(Request $request, int $id, bool $mustBeEnabled, Closure $do, int $status = 200): JsonResponse
    {
        $page = Page::query()->find($id);
        if ($page === null) {
            return response()->json(['code' => 'PAGE_NOT_FOUND', 'message' => '没有这个页面'], 404);
        }
        if (! $this->gate->canDesign($this->userId($request), (bool) $request->attributes->get('is_admin'), $page->system_id, $page->column_id)) {
            return response()->json(['code' => 'PAGE_FORBIDDEN', 'message' => '只有企业管理员、并且有这个系统设计权限的人才能做页面'], 403);
        }
        if ($mustBeEnabled) {
            $reason = $this->assistant->disabledReason($page->company_id);
            if ($reason !== null) {
                $missing = $this->assistant->opened($page->company_id);

                return response()->json(['code' => $missing ? 'ASSISTANT_NOT_CONFIGURED' : 'ASSISTANT_DISABLED', 'message' => $reason], $missing ? 503 : 403);
            }
        }
        try {
            $out = $do($page);
        } catch (AssistantError $e) {
            return response()->json(['code' => $e->errorCode, 'message' => $e->getMessage()] + ($e->data !== null ? ['data' => $e->data] : []), $e->status);
        }

        return $out instanceof JsonResponse ? $out : response()->json($out, $status);
    }
}

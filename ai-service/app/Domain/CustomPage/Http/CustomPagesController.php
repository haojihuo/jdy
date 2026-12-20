<?php

namespace App\Domain\CustomPage\Http;

use App\Domain\CustomPage\CustomPage;
use App\Domain\CustomPage\CustomPageService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 自定义页面（契约 17 · A9）。
 *
 * GET  sessions/{id}/custom-pages                      需求书 + 生成状态（顺带刷新在做的页面）+ 企业是否开通页面 AI
 * PUT  sessions/{id}/custom-pages/{page}               人工改需求书 {spec_text, name?}
 * POST sessions/{id}/custom-pages/{page}/generate-spec 让 AI 重写需求书（调模型，记账）
 * POST sessions/{id}/custom-pages/{page}/publish       系统发布后：重新交给页面 AI 生成（失败重试 / 开通后补做）
 */
class CustomPagesController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(private readonly CustomPageService $pages) {}

    public function index(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json(['data' => $this->pages->view($model, $this->userId($request))]);
    }

    public function update(Request $request, int $session, int $page): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $row = $this->findPage($model, $page);
        if ($row === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'spec_text' => ['required', 'string', 'max:20000'],
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return $this->guard(fn () => $this->pages->updateSpec($row, $data['spec_text'], $data['name'] ?? null));
    }

    public function generateSpec(Request $request, int $session, int $page): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $row = $this->findPage($model, $page);
        if ($row === null) {
            return $this->notFound();
        }

        return $this->guard(fn () => $this->pages->rewriteSpec($model, $row));
    }

    public function publish(Request $request, int $session, int $page): JsonResponse
    {
        $this->requireAiCapability($request, 'publish', '当前账号不能发布 AI 系统。');
        $model = $this->findSession($request, $session);
        $row = $this->findPage($model, $page);
        if ($row === null) {
            return $this->notFound();
        }

        return $this->guard(fn () => $this->pages->regenerate($model, $row, $this->userId($request)));
    }

    private function findPage(AiGenSession $session, int $id): ?CustomPage
    {
        return CustomPage::query()->where('company_id', $session->company_id)->where('session_id', $session->id)->whereKey($id)->first();
    }

    /** @param callable(): CustomPage $fn */
    private function guard(callable $fn): JsonResponse
    {
        try {
            return response()->json(['data' => $fn()->present()]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => 'AI_CUSTOM_PAGE_INVALID', 'message' => $e->getMessage()], 422);
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => '没有这个自定义页面。'], 404);
    }
}

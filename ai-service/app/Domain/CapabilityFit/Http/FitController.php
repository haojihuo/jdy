<?php

namespace App\Domain\CapabilityFit\Http;

use App\Domain\CapabilityFit\FitService;
use App\Domain\CustomPage\SpecWriter;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 能力匹配表（契约 17 · A8）。
 *
 * GET  sessions/{id}/capability-fit                 匹配表（需求点 / 方案 / 理由 / 把握 + 对应的自定义页面）
 * POST sessions/{id}/capability-fit/generate        重新判一遍（调模型，记账），并给新判出的自定义页面写需求书
 * PUT  sessions/{id}/capability-fit/{point}         人工改判 {solution, reason?, page_name?}
 *
 * 模型失败（DeepSeekException / GenerationFailedException / QuotaException）交给全局异常渲染。
 */
class FitController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly FitService $fit,
        private readonly SpecWriter $specs,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json(['data' => $this->fit->view($model)]);
    }

    public function generate(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        if (! FitService::enabled()) {
            return response()->json(['code' => 'AI_FIT_DISABLED', 'message' => '平台关闭了能力匹配。'], 409);
        }
        $this->fit->run($model);
        $this->specs->writePending($model);

        return response()->json(['data' => $this->fit->view($model)]);
    }

    public function override(Request $request, int $session, string $point): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $data = $request->validate([
            'solution' => ['required', 'string', 'max:32'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:200'],
            'page_name' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        try {
            $this->fit->override($model, $point, $data['solution'], $data['reason'] ?? null, $data['page_name'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => 'AI_FIT_INVALID', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->fit->view($model)]);
    }
}

<?php

namespace App\Http\Middleware;

use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置）：GET /approval-runtime/tasks/mine 的每一行补
 * node_kind（approve / notify / handle）、jdy2_remind_count、jdy2_reminded_at，
 * 待办列表据此标「告知确认」「下发办理」「已催办」。只加字段，不改原有字段；出错原样返回。
 */
class Jdy2FlowKindTap
{
    public function __construct(private readonly ApprovalRuntimeService $runtime) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items']) || ! array_is_list($data['items'])) {
            return $response;
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $data['items'] = $this->runtime->jdy2DecorateTasks($companyId, $data['items']);

        return $response->setData($data);
    }
}

<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\FormsEngineController;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay（S05-19 / S06-8）：GET /api/v1/approval-runtime/instances/by-forms 只回本人有权看的单子。
 *
 * 原来按表单编号就能查到任何单子走到哪一步、谁在处理。现在满足其一才回：
 *   - 自己是发起人、审批人或抄送人（workflow-service 给的 viewer.participant）；
 *   - 对这张表单有查看权限，而且发起人在数据范围内（和数据列表同一套权限头）。
 * 数据列表页只查自己列出来的单子，结果不变。看不到的当作「没有审批记录」，不报错。
 */
class Jdy2ApprovalStateScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $body = $response->getData(true);
        if (! is_array($body) || ! is_array($body['items'] ?? null)) {
            return $response;
        }
        $scopes = [];
        $items = [];
        foreach ($body['items'] as $item) {
            $viewer = is_array($item) ? ($item['viewer'] ?? null) : null;
            if (! is_array($viewer)) {
                // 审批服务还是旧版（发布有先后）：和原来一样
                $items[] = $item;

                continue;
            }
            unset($item['viewer']);
            if (($viewer['participant'] ?? false) === true) {
                $items[] = $item;

                continue;
            }
            $column = (int) ($viewer['column_id'] ?? 0);
            $scopes[$column] ??= $this->scope($request, $column);
            if ($scopes[$column] === '*' || in_array((string) (int) ($viewer['initiator_id'] ?? 0), explode(',', $scopes[$column]), true)) {
                $items[] = $item;
            }
        }
        $body['items'] = $items;
        $response->setData($body);

        return $response;
    }

    /** 这个人在这张表单上能看到谁建的数据：'*' 全部，逗号分隔的用户号，或空串（都看不到） */
    private function scope(Request $request, int $columnId): string
    {
        if ($columnId <= 0) {
            return '';
        }
        try {
            $headers = (new \ReflectionMethod(FormsEngineController::class, 'resolvePublishAccessHeaders'))->invoke(
                app(FormsEngineController::class), $request, ['system_id' => (int) $request->input('system_id', 0), 'column_id' => $columnId]
            );
        } catch (\Throwable) {
            return '';
        }

        return is_array($headers) && ($headers['X-Form-Can-Read'] ?? '0') === '1' ? (string) ($headers['X-Form-Created-By-In'] ?? '') : '';
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-130）：审批列表接口的三个限制。
 * 管 GET /approval-runtime/tasks/mine、/tasks/mine/count、/instances/mine。
 *
 * 原来的问题：
 *   - system_ids 不限个数，每个 id 至少两次 information_schema 查询再加一次联表，传 5000 个就是一万多次查询；
 *   - 不分页，每个应用最多 200 行、每行带整份 form_data，首页只为了数个数也要拉几百 KB。
 *
 * 现在：
 *   - system_ids 超过上限（默认 200，.env 的 JDY2_APPROVAL_MAX_SYSTEM_IDS）直接 422；
 *   - 两个列表接口支持可选的 page / per_page（不带就和原来一样返回全部）：带了就只返回那一页，
 *     并多给一个 pagination { total, page, per_page, last_page }。total 是上游单次上限（200 条）以内的条数；
 *   - 可选 omit_form_data=1：每行去掉 form_data（列表页、数个数都用不着它）。
 *
 * 分页是在上游查出结果之后切的：省的是传输和前端渲染，数据库那一侧的开销没有变（上游本来就有 200 条上限）。
 */
class Jdy2ApprovalListGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $max = max(1, (int) config('jdy2_audit.max_system_ids', 200));
        $raw = $request->query('system_ids');
        $count = 0;
        if (is_string($raw) && $raw !== '') {
            $count = substr_count($raw, ',') + 1;
        } elseif (is_array($raw)) {
            $count = count($raw);
        }
        if ($count > $max) {
            return response()->json([
                'code' => 'TOO_MANY_SYSTEM_IDS',
                'message' => "system_ids 一次最多 {$max} 个",
            ], 422);
        }

        $response = $next($request);

        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $omit = $request->boolean('omit_form_data');
        $paged = $request->query('page') !== null || $request->query('per_page') !== null;
        if (! $omit && ! $paged) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items']) || ! array_is_list($data['items'])) {
            return $response;
        }
        $items = $data['items'];

        if ($paged) {
            $total = count($items);
            $perPage = min(200, max(1, (int) $request->query('per_page', 20)));
            $page = max(1, (int) $request->query('page', 1));
            $items = array_slice($items, ($page - 1) * $perPage, $perPage);
            $data['pagination'] = [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ];
        }
        if ($omit) {
            foreach ($items as $i => $item) {
                if (is_array($item)) {
                    unset($items[$i]['form_data']);
                }
            }
        }
        $data['items'] = $items;

        return $response->setData($data);
    }
}

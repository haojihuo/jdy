<?php

namespace App\Services\SystemApps;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

/**
 * 网关读取未发布设计前，核对当前用户的可搭建系统范围。
 *
 * 公司服务的 designable 列表已经包含超管（全部应用）和按搭建范围过滤后的应用。
 * 数据工厂直连公司服务或表单服务，不经过这里。
 */
class DesignableSystemAuthorizer
{
    public function authorize(int $companyId, int $userId, int $systemAppId): ?JsonResponse
    {
        if ($systemAppId <= 0) {
            return response()->json(['message' => '该应用不在表单设计器可用范围内'], 403);
        }

        $r = Http::timeout((int) config('atomic.company_timeout', 15))
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/designable');

        if ($r->status() === 403) {
            return response()->json($r->json() ?: ['message' => '该应用不在表单设计器可用范围内'], 403);
        }
        if ($r->failed()) {
            return response()->json([
                'message' => '无法校验表单设计器权限',
                'upstream_status' => $r->status(),
            ], 502);
        }

        $payload = $r->json();
        $items = [];
        if (is_array($payload)) {
            if (isset($payload['items']) && is_array($payload['items'])) {
                $items = $payload['items'];
            } elseif (array_is_list($payload)) {
                $items = $payload;
            }
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? $item['system_app_id'] ?? $item['system_id'] ?? 0);
            if ($id === $systemAppId) {
                return null;
            }
        }

        return response()->json(['message' => '该应用不在表单设计器可用范围内'], 403);
    }
}

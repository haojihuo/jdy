<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SystemApps\DeletedFormPushTaskStopper;
use App\Support\Jdy2\ClosedSystems;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\SystemCloseImpact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §3.1）。
 * 关闭、恢复、看影响的权限由 Jdy2DesignScopeGuard 在前面核（和改名一样）；最后的删除只给企业超级管理员，company-service 还会再核一次。
 */
class Jdy2SystemCloseController extends Controller
{
    public function impact(Request $request, int $id): JsonResponse
    {
        return response()->json(SystemCloseImpact::of($request, $id), 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        return $this->forward($request, $id, 'close');
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        return $this->forward($request, $id, 'reopen');
    }

    public function destroy(Request $request, int $id, DeletedFormPushTaskStopper $stopper): JsonResponse
    {
        if (! GatewayIdentity::isSuperAdmin(GatewayIdentity::companyId($request), GatewayIdentity::userId($request))) {
            return response()->json(['code' => 'SUPER_ADMIN_ONLY', 'message' => '只有企业超级管理员可以删除系统'], 403);
        }
        $r = $this->forward($request, $id, 'destroy', ['confirm_text' => (string) $request->input('confirm_text', '')]);
        $out = $r->getData(true);
        $columns = array_map('intval', (array) ($out['deleted_form_column_ids'] ?? []));
        if ($r->isSuccessful() && $columns !== []) {
            $out['push_task_stop'] = $stopper->stop(GatewayIdentity::companyId($request), $id, $columns, (string) $request->bearerToken());
            $r->setData($out);
        }

        return $r;
    }

    /** @param array<string, string> $body */
    private function forward(Request $request, int $id, string $op, array $body = []): JsonResponse
    {
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => __('api.missing_auth_context')], 401);
        }
        try {
            $r = Http::timeout(60)->acceptJson()->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->post(rtrim((string) config('atomic.company_url'), '/')."/api/v1/system-apps/{$id}/{$op}", $body);
        } catch (Throwable) {
            return response()->json(['code' => 'SYSTEM_CLOSE_UNKNOWN', 'message' => '没有收到处理结果，请刷新列表看看是否已经生效'], 502);
        }
        ClosedSystems::forget($companyId);

        return response()->json($r->json() ?? ['message' => '处理失败，请稍后重试'], $r->status());
    }
}

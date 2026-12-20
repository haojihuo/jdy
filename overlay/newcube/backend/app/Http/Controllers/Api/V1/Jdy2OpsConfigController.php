<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\OpsConfigSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 功能配置总览（overlay 新增文件，平台后台 W4；方案 product/admin-plan/A4 §2.3 C2、§2.6）。
 *
 *   GET  /api/v1/ops/config/status   读 root 生成的脱敏快照（OpsConfigSnapshot 再投影、再扫一遍），只读
 *   POST /api/v1/ops/config/probe    「立即探测」：在触发目录建空文件，root 的 cron 每分钟看到就重跑；不接受任何参数
 *
 * 只给平台企业的超管 / 管理员（D3：BillingContext::isPlatformAdmin，与 /billing/admin 同一个判断；Jdy2PlatformRouteGuard 先拦一道）。
 * OPS_CONFIG_STATUS_ENABLED=false 时两个接口都 404。第一波没有任何改配置的接口（D6），也没有任何显示 / 输入密钥的入口（A4 §2.6）。
 */
class Jdy2OpsConfigController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => OpsConfigSnapshot::load()])
            ->header('Cache-Control', 'no-store');
    }

    public function probe(Request $request): JsonResponse
    {
        if (($deny = $this->deny($request)) !== null) {
            return $deny;
        }
        $interval = (int) config('jdy2_ops_config.probe_min_interval', 60);
        if (OpsConfigSnapshot::probePending()) {
            return $this->queued('pending', $interval);
        }
        if (! Cache::add('jdy2_ops_config_probe_at', time(), $interval)) {
            $at = (int) Cache::get('jdy2_ops_config_probe_at', time());

            return response()->json([
                'code' => 'PROBE_TOO_FREQUENT',
                'message' => '刚探测过，请稍后再试',
                'data' => ['retry_after' => max(1, $at + $interval - time())],
            ], 429)->header('Retry-After', (string) max(1, $at + $interval - time()));
        }
        $r = OpsConfigSnapshot::requestProbe();
        Log::info('jdy2_ops_config.probe_requested', [
            'result' => $r,
            'company_id' => GatewayIdentity::companyId($request),
            'user_id' => GatewayIdentity::userId($request),
            'ip' => $request->ip(),
        ]);
        if ($r === 'unavailable') {
            Cache::forget('jdy2_ops_config_probe_at');

            return response()->json(['code' => 'PROBE_UNAVAILABLE', 'message' => '探测触发目录不可用（33-config-status.sh 没装？）'], 503);
        }

        return $this->queued($r, $interval);
    }

    private function queued(string $state, int $interval): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => [
            'state' => $state,            // queued = 刚建了触发文件；pending = 上一个还没处理
            'requested_at' => time(),
            'expect_within_seconds' => 90, // cron 每分钟检查一次，跑一遍约 1–10 秒
            'min_interval_seconds' => $interval,
        ]]);
    }

    private function deny(Request $request): ?JsonResponse
    {
        if (! (bool) config('jdy2_ops_config.enabled', true)) {
            return response()->json(['message' => 'Not Found'], 404);
        }
        if (! BillingContext::isPlatformAdmin($request)) {
            return response()->json(['code' => 'PLATFORM_ONLY', 'message' => '该功能仅平台管理员可用'], 403);
        }

        return null;
    }
}

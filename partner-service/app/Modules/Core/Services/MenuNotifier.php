<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 某家企业的伙伴身份 / 团队分工变了 → 告诉网关「这家企业的伙伴菜单缓存作废」。
 * 网关一侧是 POST /api/v1/internal/jdy2/partner/menu-changed（Jdy2PartnerMenuNotifyController），只清这一家企业。
 *
 * 为什么要推：网关把 menu-context 缓存 60 秒。刚发起申请时前端马上重拉菜单，会拿到「还不是伙伴」的旧菜单，进伙伴中心就是 403。
 * 本服务自己的缓存不用清：MenuContext 的缓存键带了身份和分工的指纹，一变就换键，几台机器都一样。
 *
 * 约定同 GatewayNotifier：事务提交之后调；从不抛异常；推不到只记 warning，网关 60 秒后自己过期。
 * 地址、开关与 GatewayNotifier 共用 delegation.gateway_url（空串 = 关闭，单测默认关闭）。
 */
class MenuNotifier
{
    public const PATH = '/api/v1/internal/jdy2/partner/menu-changed';

    private const DEFAULT_URL = 'http://127.0.0.1:8081';

    public function companyChanged(int $companyId): bool
    {
        if ($companyId <= 0) {
            return true; // 自然人主体没有企业菜单
        }
        $base = config('delegation.gateway_url');
        $base = $base === null ? self::DEFAULT_URL : rtrim(trim((string) $base), '/');
        $token = (string) config('partner.internal_token', '');
        if ($base === '' || $token === '') {
            return false;
        }
        try {
            // 在用户请求里同步调，超时压短：宁可等 60 秒过期，也不让申请 / 审核卡住
            $r = Http::connectTimeout(0.5)->timeout(1.5)->withHeaders([
                'Accept' => 'application/json', 'X-Service-Name' => 'partner-service', 'X-Partner-Internal-Token' => $token,
            ])->post($base.self::PATH, ['company_id' => $companyId]);
            if ($r->successful()) {
                return true;
            }
            Log::warning('partner.menu_notify_rejected', ['company_id' => $companyId, 'status' => $r->status()]);
        } catch (Throwable $e) {
            Log::warning('partner.menu_notify_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return false;
    }
}

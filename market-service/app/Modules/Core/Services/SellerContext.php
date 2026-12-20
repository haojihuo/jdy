<?php

namespace App\Modules\Core\Services;

use App\Support\MarketException;
use Illuminate\Support\Facades\Cache;

/**
 * 卖家上下文（契约 §4.2）：调 MB 的 partner 内部口 GET /internal/partner/market/seller-context，缓存 60 秒。
 * 不是伙伴 / partner 没实现 → null。partner 不可用 → 抛 UPSTREAM_UNAVAILABLE（伙伴端写操作 fail-closed）。
 * 形状由 MB 定（P1），MA 只用到：subject_id、team_roles[]、memberships[]（{id, role_code, status, flags[]}）。
 * 平台企业（config market.platform_company_ids）固定返回平台卖家 {subject_id:0, platform:true}，不调 partner。
 */
final class SellerContext
{
    public function __construct(private readonly PartnerClient $partner) {}

    public function forCompany(int $companyId, ?int $userId = null): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        if (in_array($companyId, (array) config('market.platform_company_ids', []), true)) {
            return ['subject_id' => 0, 'platform' => true, 'company_id' => $companyId, 'team_roles' => ['owner'], 'memberships' => []];
        }
        $key = 'mkt:seller:'.$companyId.':'.(int) $userId;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['v'];
        }
        try {
            $d = $this->partner->sellerContext($companyId, (int) $userId);
            $v = (int) ($d['subject_id'] ?? 0) > 0 ? $d : null;
        } catch (MarketException $e) {
            if (in_array($e->errorCode, ['UPSTREAM_NOT_SUPPORTED', 'PARTNER_NOT_FOUND', 'NOT_FOUND'], true)) {
                $v = null;
            } else {
                throw $e;
            }
        }
        Cache::put($key, ['v' => $v], (int) config('market.partner.seller_cache_seconds', 60));

        return $v;
    }
}

<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Support\HttpJson;
use App\Support\MarketException;

/**
 * 一个用户此刻还是不是平台企业的有效管理员（契约 61 §3：批准和执行前都要重新查，不能信发起时存的）。
 * 问网关内部口 GET /api/v1/internal/market/platform-staff?company_id=&user_id= → {user_id, active: bool, level, reason}。
 * 查不到（没配地址、连不上、接口还没有、返回看不懂）一律抛 503 UPSTREAM_UNAVAILABLE：调用方不执行，单子保持待审。
 */
class PlatformStaff
{
    /** @param int $companyId 平台企业编号：平台管理员请求里网关给的那个 */
    public function active(int $userId, int $companyId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $base = (string) config('market.gateway.url');
        if ($base === '') {
            throw $this->unknown();
        }
        try {
            $d = HttpJson::send('gateway', 'GET', $base.'/api/v1/internal/market/platform-staff?company_id='.$companyId.'&user_id='.$userId, [
                'X-Market-Internal-Token' => (string) config('market.internal_token'), 'X-Service-Name' => 'market-service',
            ], [], (int) config('market.gateway.timeout', 3));
        } catch (MarketException) {
            throw $this->unknown();
        }
        if (! is_bool($d['active'] ?? null) || (int) ($d['user_id'] ?? $userId) !== $userId) {
            throw $this->unknown();
        }

        return $d['active'];
    }

    private function unknown(): MarketException
    {
        return MarketException::upstream('gateway', '暂时查不到员工状态，这次没有执行，请稍后再试');
    }
}

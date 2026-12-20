<?php

namespace App\Market\Support;

use App\Support\InstallerException;
use Illuminate\Support\Facades\Http;

/**
 * ME（MD 复核 S3，P2）：往已有系统里装（into_system / onto_form）前核操作人对目标系统的设计权。
 * 口径与网关 DesignableSystemAuthorizer 一致：company-service GET /api/v1/system-apps/designable（超管 = 全部系统，
 * 其余按搭建范围过滤）；403 = 没有任何可搭建系统。查不了一律拒（fail-closed）。
 */
class DesignAccess
{
    public function canDesign(int $company, int $user, int $system): bool
    {
        if ($company <= 0 || $user <= 0 || $system <= 0) {
            return false;
        }
        $token = (string) config('installer.services.internal_service_token', '');
        try {
            $r = Http::timeout((int) config('installer.services.timeout', 30))->acceptJson()->withHeaders(array_filter([
                'X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user,
                'X-Internal-Service-Token' => $token !== '' ? $token : null, 'X-Service-Name' => 'installer-service',
            ]))->get(config('installer.services.company').'/api/v1/system-apps/designable');
        } catch (\Throwable) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '核对设计权限时 company-service 连不上', 503, ['service' => 'company-service']);
        }
        if ($r->status() === 403) {
            return false;
        }
        if ($r->failed()) {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '核对设计权限失败（HTTP '.$r->status().'）', 503, ['service' => 'company-service']);
        }
        $p = $r->json();
        $items = is_array($p) ? (isset($p['items']) && is_array($p['items']) ? $p['items'] : (isset($p['data']['items']) && is_array($p['data']['items']) ? $p['data']['items'] : (array_is_list($p) ? $p : []))) : [];
        foreach ($items as $it) {
            if (is_array($it) && (int) ($it['id'] ?? $it['system_app_id'] ?? $it['system_id'] ?? 0) === $system) {
                return true;
            }
        }

        return false;
    }
}

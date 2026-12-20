<?php

namespace App\SiteAdmin\Support;

use App\SiteDelegate\Models\DelegateGrant;
use App\SiteDelegate\Services\Grants;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 代客调整要客户事先授权。FD7 起改用 Q3 的官网授权（Q3.md §5.3）：客户超管在「官网 → 代建授权」里「授权平台协助」，
 * 得到一张 grantee_type = platform_staff 的授权（≤ 30 天、可续期、随时撤销、有访问记录）；不再借用第三波 Y3 的只读「平台协助授权」。
 * 结果：source = site_delegate（查到了，active 可能为空）/ off（site_admin.assist_require_grant=false，仅开发环境）/
 *       unavailable（代建授权功能关着或表没迁 → 不能代客调整，fail-closed）。
 * 每次查库不缓存：撤销 / 过期立即失效。
 */
class GrantChecker
{
    /** @return array{source: string, active: ?array, grants: list<array<string, mixed>>, grant: ?DelegateGrant} */
    public function forCompany(int $companyId, int $operatorUserId, int $operatorCompanyId): array
    {
        if (! (bool) config('site_admin.assist_require_grant', true)) {
            return ['source' => 'off', 'active' => null, 'grants' => [], 'grant' => null];
        }
        if ($companyId <= 0 || ! (bool) config('site_delegate.enabled', true)) {
            return ['source' => 'unavailable', 'active' => null, 'grants' => [], 'grant' => null];
        }
        try {
            if (! Schema::hasColumn('site_delegate_grants', 'grantee_type')) {
                return ['source' => 'unavailable', 'active' => null, 'grants' => [], 'grant' => null];
            }
            $active = Grants::activePlatformGrant($companyId);
            $grants = array_map(static fn (DelegateGrant $g): array => self::row($g), Grants::platformGrants($companyId));
        } catch (Throwable $e) {
            Log::warning('site_admin.grant_unavailable', ['error' => class_basename($e)]);

            return ['source' => 'unavailable', 'active' => null, 'grants' => [], 'grant' => null];
        }

        return ['source' => 'site_delegate', 'active' => $active !== null ? self::row($active) : null, 'grants' => $grants, 'grant' => $active];
    }

    /** @return array<string, mixed> 形状同原 Y3 授权行（平台端页面不用改字段） */
    private static function row(DelegateGrant $g): array
    {
        $eff = $g->effectiveStatus();

        return [
            'id' => (int) $g->id,
            'grant_no' => (string) $g->grant_no,
            'scope' => (string) $g->scope,
            'effective_status' => $eff,
            'expires_at' => Grants::iso($g->expires_at),
            'remaining_seconds' => $eff === 'active' ? max(0, $g->expires_at->getTimestamp() - time()) : 0,
            'granted_by_name' => null,
            'granted_by' => (int) $g->granted_by,
            'ticket_no' => null,
            'note' => $g->note,
        ];
    }
}

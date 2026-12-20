<?php

namespace App\SiteDelegate\Services;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\SiteDelegate\Models\DelegateGrant;
use Illuminate\Http\Request;

/**
 * 代建相关审计（J8 一律 log-service，经 S1 的 SiteAudit → jdy-log-client outbox）。
 *   授权的授予 / 续期 / 撤销 / 改直接发布、发布申请的批准 / 驳回：side = tenant（客户操作）；
 *   代建身份的每个写请求、被拦的请求、发布申请：side = delegate（SiteActor type=partner）。
 */
final class DelegateAudit
{
    public static function partnerActor(Request $request, DelegateGrant $grant, int $userId): SiteActor
    {
        $rid = (string) $request->headers->get('X-Request-Id', '');

        return new SiteActor('partner', $userId, (int) $grant->company_id, null, (int) $grant->partner_subject_id,
            (string) $request->ip(), preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1 ? $rid : '');
    }

    public static function tenantActor(Request $request): SiteActor
    {
        $rid = (string) $request->headers->get('X-Request-Id', '');

        return new SiteActor('tenant', (int) $request->headers->get('X-User-Id', 0), (int) $request->headers->get('X-Company-Id', 0), null, null,
            (string) $request->ip(), preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1 ? $rid : '');
    }

    /** @param  array<string, mixed>  $detail */
    public static function record(SiteActor $actor, string $action, ?Site $site, DelegateGrant $grant, array $detail = [], string $result = 'success'): void
    {
        if ($site === null) {
            // 还没开通官网时也要记到客户企业名下（SiteAudit 按 $site->company_id 归属；不落库的临时对象，target_id 为空）
            $site = new Site;
            $site->company_id = (int) $grant->company_id;
        }
        SiteAudit::record($actor, 'delegate.'.$action, $site, ['grant_no' => $grant->grant_no, 'partner_subject_id' => (int) $grant->partner_subject_id] + $detail, $result, 3);
    }
}

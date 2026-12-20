<?php

namespace App\SiteDelegate\Http\Controllers;

use App\Site\Support\SiteException;
use App\SiteDelegate\Services\DelegateAudit;
use App\SiteDelegate\Services\Grants;
use App\SiteDelegate\Services\PublishRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 企业端「授权管理」与「确认发布」（/api/v1/website/delegate/*，挂 S1 的 site.tenant：网关口令 + 企业管理员）。
 * 代建身份进不来（PathPolicy 对 delegate/** 一律 403）。授予 / 续期 / 改「允许直接发布」只给企业超管（把官网交给外部的人）；
 * 撤销、查看访问记录、批准 / 驳回发布：企业超管和管理员都可以。
 */
class TenantDelegateController extends Controller
{
    public function __construct(private readonly Grants $grants, private readonly PublishRequests $publish) {}

    public function grants(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);

        return $this->ok([
            'enabled' => (bool) config('site_delegate.enabled', true),
            'max_days' => (int) config('site_delegate.max_days', 30),
            'default_days' => (int) config('site_delegate.default_days', 14),
            'partner_check' => (bool) config('site_delegate.require_partner_check', true),
            'can_grant' => $this->role($request) === 'super_admin',
            'items' => $this->grants->listForCompany($cid),
        ]);
    }

    public function candidates(Request $request): JsonResponse
    {
        return $this->ok(['items' => $this->grants->candidates($this->companyId($request))]);
    }

    public function create(Request $request): JsonResponse
    {
        $this->writable();
        $this->superAdmin($request);
        // FD7（Q3.md §5.3）：grantee_type = partner（默认，服务商代建，要服务单）/ platform_staff（授权平台员工代客调整，S5）
        $type = (string) $request->input('grantee_type', 'partner');
        if (! in_array($type, ['partner', 'platform_staff'], true)) {
            throw new SiteException(422, 'SITE_INVALID', '被授权方只能是服务商或平台', ['errors' => [['path' => 'grantee_type', 'code' => 'not_in_enum', 'message' => 'partner / platform_staff']]]);
        }
        if ($type === 'platform_staff') {
            $in = $request->validate(['days' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:200']]);
            $g = $this->grants->createForPlatform($this->companyId($request), $this->userId($request), DelegateAudit::tenantActor($request), $in);

            return $this->ok(['grant' => Grants::shape($g)], 201);
        }
        $in = $request->validate([
            'work_order_no' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'days' => ['nullable', 'integer'],
            'allow_direct_publish' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $g = $this->grants->create($this->companyId($request), $this->userId($request), DelegateAudit::tenantActor($request), $in);

        return $this->ok(['grant' => Grants::shape($g)], 201);
    }

    public function renew(Request $request, string $grantNo): JsonResponse
    {
        $this->writable();
        $this->superAdmin($request);
        $g = $this->grants->renew($this->companyId($request), $grantNo, $request->input('days'), DelegateAudit::tenantActor($request));

        return $this->ok(['grant' => Grants::shape($g)]);
    }

    public function update(Request $request, string $grantNo): JsonResponse
    {
        $this->writable();
        $this->superAdmin($request);
        $in = $request->validate(['allow_direct_publish' => ['required', 'boolean']]);
        $g = $this->grants->setDirectPublish($this->companyId($request), $grantNo, (bool) $in['allow_direct_publish'], DelegateAudit::tenantActor($request));

        return $this->ok(['grant' => Grants::shape($g)]);
    }

    /** 撤销：开关关着也允许（收回权限永远可以做） */
    public function revoke(Request $request, string $grantNo): JsonResponse
    {
        $in = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $g = $this->grants->revoke($this->companyId($request), $grantNo, (string) ($in['reason'] ?? ''), DelegateAudit::tenantActor($request));

        return $this->ok(['grant' => Grants::shape($g)]);
    }

    public function logs(Request $request, string $grantNo): JsonResponse
    {
        return $this->ok($this->grants->accessLogs($this->companyId($request), $grantNo, (int) $request->query('page', 1), (int) $request->query('size', 20)));
    }

    public function publishRequests(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, ['pending', 'approved', 'rejected', 'cancelled', 'expired', 'all'], true) ? $status : 'all';

        return $this->ok(['items' => $this->publish->listForCompany($this->companyId($request), $status)]);
    }

    public function approve(Request $request, string $requestNo): JsonResponse
    {
        $this->writable();
        $in = $request->validate(['confirm_changed' => ['nullable', 'boolean']]);
        $r = $this->publish->approve($this->companyId($request), $requestNo, (bool) ($in['confirm_changed'] ?? false), DelegateAudit::tenantActor($request));

        return $this->ok(['request' => PublishRequests::shape($r)]);
    }

    public function reject(Request $request, string $requestNo): JsonResponse
    {
        $in = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $r = $this->publish->reject($this->companyId($request), $requestNo, (string) $in['reason'], DelegateAudit::tenantActor($request));

        return $this->ok(['request' => PublishRequests::shape($r)]);
    }

    /** 客户端待办角标：待确认的发布申请 + 生效中的授权数 */
    public function todo(Request $request): JsonResponse
    {
        $cid = $this->companyId($request);

        return $this->ok([
            'pending_publish' => $this->publish->pendingCount($cid),
            'active_grants' => \App\SiteDelegate\Models\DelegateGrant::query()->where('company_id', $cid)->where('status', 'active')->where('expires_at', '>', now())->count(),
        ]);
    }

    // ───────────────────────── 小工具 ─────────────────────────

    private function companyId(Request $request): int
    {
        $cid = (int) ($request->attributes->get('company_id') ?: $request->headers->get('X-Company-Id', 0));
        if ($cid <= 0) {
            throw new SiteException(401, 'MISSING_AUTH_CONTEXT', '未登录或没有选择企业');
        }

        return $cid;
    }

    private function userId(Request $request): int
    {
        return (int) ($request->attributes->get('user_id') ?: $request->headers->get('X-User-Id', 0));
    }

    /** S1 site.admin 问 company-service 得到的等级（super_admin / admin）；网关头只作兜底 */
    private function role(Request $request): string
    {
        $level = $request->attributes->get('level');

        return is_string($level) && $level !== '' ? $level : strtolower((string) $request->headers->get('X-Company-Role', ''));
    }

    private function superAdmin(Request $request): void
    {
        if ($this->role($request) !== 'super_admin') {
            throw SiteException::forbidden('SITE_DELEGATE_SUPER_ADMIN_ONLY', '只有企业超级管理员能授权服务商代建官网');
        }
    }

    private function writable(): void
    {
        if (! (bool) config('site_delegate.enabled', true)) {
            throw SiteException::forbidden('SITE_DELEGATE_DISABLED', '代建授权功能未开启');
        }
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}

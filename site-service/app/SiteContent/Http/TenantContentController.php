<?php

namespace App\SiteContent\Http;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteAdmin\Support\AdminJson;
use App\SiteContent\ContentBindings;
use App\SiteContent\Provisioner;
use App\SiteSafety\SafetyReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 企业端（/api/v1/website/content/*、/api/v1/website/review；中间件 site.tenant = 网关口令 + 企业管理员）：
 *   GET  content/forms             5 类内容各绑了哪张表单 + 开通进度（S3 编辑器用 bound.field_map 预填区块 source.map / lead_form）
 *   POST content/provision         一键创建 / 重试（以当前管理员身份建表单）
 *   PUT  content/forms/{kind}      兜底：选一张已有表单 {system_id, column_id}
 *   GET  content/candidates        本企业可选的表单（应用 → 表单栏目）
 *   GET  review                    本站最近一次内容安全审核（含驳回原因与命中，客户自己改）
 * 企业号一律取网关头（X-Company-Id），不收前端传的 company_id。
 */
final class TenantContentController
{
    public function __construct(private readonly ContentBindings $bindings) {}

    public function forms(Request $request): JsonResponse
    {
        return AdminJson::ok($this->bindings->state(self::actor($request)->companyId));
    }

    public function provision(Request $request): JsonResponse
    {
        $a = self::actor($request);

        return AdminJson::ok(app(Provisioner::class)->run($a->companyId, $a->userId, $a));
    }

    public function bind(Request $request, string $kind): JsonResponse
    {
        $a = self::actor($request);
        $this->bindings->bindExisting($a->companyId, $a->userId, $kind, (int) $request->input('system_id', 0), (int) $request->input('column_id', 0));
        SiteAudit::record($a, 'content.bind', null, ['kind' => $kind, 'system_id' => (int) $request->input('system_id'), 'column_id' => (int) $request->input('column_id')]);

        return AdminJson::ok($this->bindings->state($a->companyId));
    }

    public function candidates(Request $request): JsonResponse
    {
        $a = self::actor($request);

        return AdminJson::ok($this->bindings->candidates($a->companyId, $a->userId));
    }

    public function review(Request $request): JsonResponse
    {
        $a = self::actor($request);
        $site = \App\Site\Models\Site::query()->where('company_id', $a->companyId)->first();
        if ($site === null) {
            throw SiteException::notFound();
        }

        return AdminJson::ok(app(SafetyReviews::class)->tenantStatus($site));
    }

    private static function actor(Request $request): SiteActor
    {
        $a = SiteActor::fromRequest($request);
        if ($a->companyId <= 0 || $a->userId <= 0) {
            throw new SiteException(401, 'SITE_UNAUTHENTICATED', '缺少企业或登录身份');
        }

        return new SiteActor('tenant', $a->userId, $a->companyId, null, null, $a->ip, $a->requestId);
    }
}

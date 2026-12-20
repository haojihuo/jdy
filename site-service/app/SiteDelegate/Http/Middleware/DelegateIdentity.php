<?php

namespace App\SiteDelegate\Http\Middleware;

use App\Site\Models\Site;
use App\Site\Support\SiteException;
use App\SiteDelegate\Models\DelegateGrant;
use App\SiteDelegate\Services\DelegateAudit;
use App\SiteDelegate\Services\DelegateSignature as Sig;
use App\SiteDelegate\Services\Grants;
use App\SiteDelegate\Services\PartnerCheck;
use App\SiteDelegate\Services\PathPolicy;
use App\SiteDelegate\Services\PublishRequests;
use App\SiteDelegate\Services\SourceLock;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 代建身份识别与收窄（Q3 安全重点；SiteDelegateServiceProvider 把它 prepend 进 api 组 = 本服务所有 /api/* 路由的最外层）。
 *
 * 没有 X-Site-Delegate-Grant 头 → 普通请求，原样放行（只拦一种异常：X-Company-Role 是代建标记却没有授权头）。
 * 有 → 依次：
 *   1. SITE_DELEGATE_ENABLED；网关口令（X-Site-Gateway-Token，与 S1 site.gateway 同一把）；
 *   2. 签名（DelegateSignature：授权号 + 客户企业 + 服务商员工 + 服务商企业 + 角色 + 时间 + 方法 + 路径），时间窗 5 分钟；
 *   3. 只认 /api/v1/website/*（J5「范围只放 website:*」；其他任何前缀 403）；
 *   4. 授权：存在、属于这家客户企业、发给这家服务商企业、当前生效（撤销 / 过期**立即**失效：每次查库不缓存）、员工可用（管理员 / 被指派）；
 *   5. 服务商仍是正常伙伴（PartnerCheck，60 秒缓存，查不到 fail-closed）；
 *   6. PathPolicy（默认拒绝的段白名单；授权管理、撤回、改 slug、AI 一律拒；发布没「直接发布」权限 → 转成待客户确认）；
 *   7. 数据来源锁（SourceLock）：写请求里不许出现站点草稿里没有的 {system_id, column_id}；
 *   8. 放行：写请求属性 site_delegate（verified）、site_actor_type=partner、site_partner_id；S1 的 site.admin 经钩子问 DelegateSiteAdmin，
 *      只认这里核验过的上下文（企业 / 用户对得上）才按管理员放行，否则仍按 S1 问 company-service（服务商员工必然不是客户的管理员 → 403）；
 *      响应后记访问记录（site_delegate_access_logs），写操作 / 被拒的请求进 log-service 审计（side=delegate），成功的写把 sites.built_by 记成 partner:<id>。
 * fail-closed：本中间件或解析器没挂上时，S1 的 RequireSiteAdmin 问 company-service，服务商员工不是客户企业成员 → 403。
 */
class DelegateIdentity
{
    public const ATTR = 'site_delegate';

    private const PREFIX = 'api/v1/website';

    public function __construct(
        private readonly PartnerCheck $partners,
        private readonly PublishRequests $publishRequests,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $grantNo = trim((string) $request->headers->get(Sig::HEADER_GRANT, ''));
        if ($grantNo === '') {
            if ((string) $request->headers->get('X-Company-Role', '') === Sig::ROLE_MARKER) {
                return $this->deny(403, 'SITE_DELEGATE_INVALID', '代建身份不完整');
            }
            foreach (Sig::ALL_HEADERS as $h) {
                $request->headers->remove($h);
            }

            return $next($request);
        }

        if (! (bool) config('site_delegate.enabled', true)) {
            return $this->deny(403, 'SITE_DELEGATE_DISABLED', '代建授权功能未开启');
        }
        $token = (string) config('site.gateway_token', '');
        $given = (string) $request->headers->get('X-Site-Gateway-Token', '');
        if ($token === '' || $given === '' || ! hash_equals($token, $given)) {
            return $this->deny(403, 'SITE_GATEWAY_FORBIDDEN', '只接受网关转发的请求');
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        $partnerCompanyId = (int) $request->headers->get(Sig::HEADER_PARTNER_COMPANY, 0);
        $partnerRole = strtolower((string) $request->headers->get(Sig::HEADER_ROLE, ''));
        $ts = (int) $request->headers->get(Sig::HEADER_TS, 0);
        $sig = strtolower((string) $request->headers->get(Sig::HEADER_SIG, ''));
        $path = Sig::normalizePath($request->path());

        if ($companyId <= 0 || $userId <= 0 || $partnerCompanyId <= 0 || $partnerCompanyId === $companyId
            || abs(time() - $ts) > (int) config('site_delegate.signature_window', 300)
            || ! Sig::verify($token, $sig, $grantNo, $companyId, $userId, $partnerCompanyId, $partnerRole, $ts, $request->method(), $path)) {
            Log::warning('site_delegate.bad_signature', ['grant' => mb_substr($grantNo, 0, 40), 'path' => mb_substr($path, 0, 120)]);

            return $this->deny(403, 'SITE_DELEGATE_INVALID', '代建身份校验失败');
        }
        if ($path !== self::PREFIX && ! str_starts_with($path, self::PREFIX.'/')) {
            return $this->deny(403, 'SITE_DELEGATE_SCOPE', '代建授权只能操作企业官网');
        }

        $grant = Grants::find($grantNo);
        // 平台员工的授权（grantee_type=platform_staff）只能从平台端入口用（S5，平台身份 + 2FA），服务商通道一律不认
        if ($grant === null || $grant->isPlatformStaff() || (int) $grant->company_id !== $companyId || (int) $grant->partner_company_id !== $partnerCompanyId) {
            return $this->deny(403, 'SITE_DELEGATE_INVALID', '代建授权不存在');
        }
        $rel = trim(substr($path, strlen(self::PREFIX)), '/');
        if (! $grant->isEffective()) {
            $this->logAccess($request, $grant, $userId, $rel, 403, 'SITE_DELEGATE_INACTIVE');

            return $this->deny(403, 'SITE_DELEGATE_INACTIVE', $grant->status === 'revoked' ? '企业已撤销代建授权' : '代建授权已过期，请联系企业续期');
        }
        if (! $grant->allowsPartnerUser($userId, $partnerRole)) {
            $this->logAccess($request, $grant, $userId, $rel, 403, 'SITE_DELEGATE_NOT_ASSIGNED');

            return $this->deny(403, 'SITE_DELEGATE_NOT_ASSIGNED', '这个代建项目没有分配给你，请联系本企业管理员');
        }
        try {
            $p = $this->partners->forCompany($partnerCompanyId);
        } catch (SiteException $e) {
            return $this->deny($e->status, $e->errorCode, $e->getMessage());
        }
        if (! $p['ok'] || ($p['subject_id'] > 0 && $p['subject_id'] !== (int) $grant->partner_subject_id)) {
            $this->logAccess($request, $grant, $userId, $rel, 403, 'SITE_DELEGATE_PARTNER_INVALID');

            return $this->deny(403, 'SITE_DELEGATE_PARTNER_INVALID', '服务商当前不是正常状态的合作伙伴，代建授权暂停使用');
        }

        $actor = DelegateAudit::partnerActor($request, $grant, $userId);
        $decision = PathPolicy::decide($request->method(), $rel, $grant);
        if ($decision[0] === 'deny') {
            $this->logAccess($request, $grant, $userId, $rel, 403, $decision[1]);
            DelegateAudit::record($actor, 'denied', null, $grant, ['method' => $request->method(), 'path' => mb_substr($rel, 0, 120), 'code' => $decision[1]], 'failure');

            return $this->deny(403, (string) $decision[1], (string) $decision[2]);
        }
        if ($decision[0] === 'publish') {
            try {
                $req = $this->publishRequests->submit($grant, $userId, trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $request->input('note', ''))), $actor);
            } catch (SiteException $e) {
                $this->logAccess($request, $grant, $userId, $rel, $e->status, $e->errorCode);

                return $this->deny($e->status, $e->errorCode, $e->getMessage());
            }
            $this->logAccess($request, $grant, $userId, $rel, 403, 'SITE_DELEGATE_PUBLISH_PENDING');

            // 403 而不是 202：S3 的发布按钮按「失败 + 提示语」显示，不会误报「发布成功」；伙伴中心外壳认这个码给成功样式的提示
            return response()->json([
                'code' => 'SITE_DELEGATE_PUBLISH_PENDING',
                'message' => '已提交给企业确认发布（申请单 '.$req->request_no.'），企业在官网后台确认后上线',
                'data' => ['request' => PublishRequests::shape($req)],
            ], 403, [], JSON_UNESCAPED_UNICODE);
        }

        // 数据来源锁：写请求里不许出现站点草稿里没有的 {system_id, column_id}（防借官网读客户表单）
        if (! in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            $bad = SourceLock::violations($request->all(), $companyId);
            if ($bad !== []) {
                $this->logAccess($request, $grant, $userId, $rel, 403, 'SITE_DELEGATE_SOURCE_FORBIDDEN');
                DelegateAudit::record($actor, 'denied', null, $grant, ['method' => $request->method(), 'path' => mb_substr($rel, 0, 120), 'code' => 'SITE_DELEGATE_SOURCE_FORBIDDEN', 'sources' => array_slice($bad, 0, 5)], 'failure');

                return $this->deny(403, 'SITE_DELEGATE_SOURCE_FORBIDDEN', '数据来源（读哪张表单）只能由企业在官网后台「内容」里选择，代建不能新接或更换');
            }
        }

        // 放行：交给 S1 的 site.tenant；site.admin 经钩子问 DelegateSiteAdmin，只认这里核验过的上下文
        foreach (Sig::ALL_HEADERS as $h) {
            $request->headers->remove($h);
        }
        $request->attributes->set('site_actor_type', 'partner');
        $request->attributes->set('site_partner_id', (int) $grant->partner_subject_id);
        $request->attributes->set(self::ATTR, [
            'verified' => true,
            'company_id' => $companyId,
            'grant_no' => (string) $grant->grant_no,
            'grant_id' => (int) $grant->id,
            'partner_subject_id' => (int) $grant->partner_subject_id,
            'partner_company_id' => (int) $grant->partner_company_id,
            'user_id' => $userId,
            'allow_direct_publish' => (bool) $grant->allow_direct_publish,
        ]);

        $response = $next($request);

        $status = $response->getStatusCode();
        $this->logAccess($request, $grant, $userId, $rel, $status, $status >= 400 ? $this->codeOf($response) : null);
        $write = ! in_array(strtoupper($request->method()), ['GET', 'HEAD'], true);
        if ($write) {
            DelegateAudit::record($actor, 'request', $this->siteOf($companyId), $grant,
                ['method' => $request->method(), 'path' => mb_substr($rel, 0, 120), 'status' => $status], $status < 400 ? 'success' : 'failure');
            if ($status < 400) {
                $this->markBuiltBy($companyId, (int) $grant->partner_subject_id);
            }
        }

        return $response;
    }

    private function logAccess(Request $request, DelegateGrant $grant, int $userId, string $rel, int $status, ?string $result): void
    {
        try {
            $rid = (string) $request->headers->get('X-Request-Id', '');
            DB::table('site_delegate_access_logs')->insert([
                'grant_id' => (int) $grant->id,
                'company_id' => (int) $grant->company_id,
                'partner_subject_id' => (int) $grant->partner_subject_id,
                'user_id' => $userId,
                'method' => substr(strtoupper($request->method()), 0, 8),
                'path' => mb_substr('/'.$rel, 0, 200),
                'status' => max(0, min(999, $status)),
                'result' => $result !== null ? mb_substr($result, 0, 32) : null,
                'ip' => mb_substr((string) $request->ip(), 0, 64) ?: null,
                'request_id' => preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) === 1 ? $rid : null,
                'created_at' => now(),
            ]);
            DB::table('site_delegate_grants')->where('id', $grant->id)->update(['last_used_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('site_delegate.access_log_failed', ['error' => class_basename($e)]);
        }
    }

    private function siteOf(int $companyId): ?Site
    {
        try {
            return Site::query()->where('company_id', $companyId)->first();
        } catch (Throwable) {
            return null;
        }
    }

    /** H10 / J5：站点 built_by = partner:<id>（谁最近代建） */
    private function markBuiltBy(int $companyId, int $subjectId): void
    {
        try {
            DB::table('sites')->where('company_id', $companyId)->where('built_by', '!=', 'partner:'.$subjectId)
                ->update(['built_by' => 'partner:'.$subjectId]);
        } catch (Throwable) {
            // 站点还没建 / S1 表还没迁：不影响请求本身
        }
    }

    private function codeOf(Response $response): ?string
    {
        $body = json_decode((string) $response->getContent(), true);

        return is_array($body) && is_string($body['code'] ?? null) ? mb_substr($body['code'], 0, 32) : 'HTTP_'.$response->getStatusCode();
    }

    private function deny(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }
}

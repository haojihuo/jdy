<?php

namespace App\SiteDelegate\Http\Controllers;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SiteDelegate\Models\DelegatePublishRequest;
use App\SiteDelegate\Services\DelegateAudit;
use App\SiteDelegate\Services\Grants;
use App\SiteDelegate\Services\PartnerCheck;
use App\SiteDelegate\Services\PublishRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 伙伴中心「代建项目」（/api/v1/site-delegate/*，PartnerGateway：服务商以自己的企业身份进来）与网关解析口。
 * 打开客户官网编辑器不走这里：前端改走网关 /api/v1/website-delegate/{grant}/*（见网关 Jdy2SiteDelegateController）。
 */
class PartnerDelegateController extends Controller
{
    public function __construct(private readonly Grants $grants, private readonly PublishRequests $publish, private readonly PartnerCheck $partners) {}

    public function projects(Request $request): JsonResponse
    {
        [$cid, $uid, $role] = $this->who($request);

        return $this->ok(['items' => $this->grants->listForPartner($cid, $uid, $role), 'is_admin' => in_array($role, ['super_admin', 'admin'], true)]);
    }

    public function project(Request $request, string $grantNo): JsonResponse
    {
        [$cid, $uid, $role] = $this->who($request);
        $g = $this->grants->forPartner($cid, $uid, $role, $grantNo);
        $row = Grants::shape($g, true);
        $row['publish_requests'] = DelegatePublishRequest::query()->where('grant_id', $g->id)->orderByDesc('id')->limit(20)->get()
            ->map(fn (DelegatePublishRequest $r) => PublishRequests::shape($r))->all();
        foreach ($this->grants->listForPartner($cid, $uid, $role) as $p) {
            if ($p['grant_no'] === $g->grant_no) {
                $row['company_name'] = $p['company_name'];
                $row['site'] = $p['site'];
            }
        }

        return $this->ok(['project' => $row]);
    }

    public function assignees(Request $request, string $grantNo): JsonResponse
    {
        [$cid, , $role] = $this->who($request);
        $this->adminOnly($role, '只有服务商企业的管理员能指派员工');
        $in = $request->validate(['user_ids' => ['present', 'array', 'max:20'], 'user_ids.*' => ['integer', 'min:1']]);
        $g = $this->grants->setAssignees($cid, $role, $grantNo, $in['user_ids'], $this->actor($request, $grantNo));

        return $this->ok(['project' => Grants::shape($g, true)]);
    }

    public function leave(Request $request, string $grantNo): JsonResponse
    {
        [$cid, , $role] = $this->who($request);
        $this->adminOnly($role, '只有服务商企业的管理员能结束代建授权');
        $in = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $g = $this->grants->partnerLeave($cid, $role, $grantNo, (string) ($in['reason'] ?? ''), $this->actor($request, $grantNo));

        return $this->ok(['project' => Grants::shape($g, true)]);
    }

    public function cancelRequest(Request $request, string $grantNo, string $requestNo): JsonResponse
    {
        [$cid, $uid, $role] = $this->who($request);
        $g = $this->grants->forPartner($cid, $uid, $role, $grantNo);
        $r = $this->publish->cancelByPartner($g, $requestNo, DelegateAudit::partnerActor($request, $g, $uid));

        return $this->ok(['request' => PublishRequests::shape($r)]);
    }

    /**
     * 网关解析口：GET /api/v1/site-delegate/internal/resolve?grant=  → {company_id, grant_no, expires_at, allow_direct_publish}
     * 与 DelegateIdentity 同一套判断（存在、发给本服务商企业、生效、员工可用、服务商正常），网关据此决定要不要转发、转给哪家企业。
     * 网关从不把浏览器请求转到 internal/*（Jdy2SiteDelegateController 拦），这里仍要网关口令。
     */
    public function resolve(Request $request): JsonResponse
    {
        [$cid, $uid, $role] = $this->who($request);
        $no = (string) $request->query('grant', '');
        $g = Grants::find($no);
        if ($g === null || $g->isPlatformStaff() || (int) $g->partner_company_id !== $cid) {
            throw new SiteException(404, 'SITE_DELEGATE_NOT_FOUND', '代建项目不存在');
        }
        if (! $g->isEffective()) {
            throw new SiteException(403, 'SITE_DELEGATE_INACTIVE', $g->status === 'revoked' ? '企业已撤销代建授权' : '代建授权已过期，请联系企业续期');
        }
        if (! $g->allowsPartnerUser($uid, $role)) {
            throw new SiteException(403, 'SITE_DELEGATE_NOT_ASSIGNED', '这个代建项目没有分配给你，请联系本企业管理员');
        }
        $p = $this->partners->forCompany($cid);
        if (! $p['ok'] || ($p['subject_id'] > 0 && $p['subject_id'] !== (int) $g->partner_subject_id)) {
            throw new SiteException(403, 'SITE_DELEGATE_PARTNER_INVALID', '服务商当前不是正常状态的合作伙伴，代建授权暂停使用');
        }

        return $this->ok([
            'grant_no' => (string) $g->grant_no,
            'company_id' => (int) $g->company_id,
            'partner_subject_id' => (int) $g->partner_subject_id,
            'expires_at' => Grants::iso($g->expires_at),
            'allow_direct_publish' => (bool) $g->allow_direct_publish,
        ]);
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function who(Request $request): array
    {
        return [(int) $request->attributes->get('sd_company_id'), (int) $request->attributes->get('sd_user_id'), (string) $request->attributes->get('sd_role', 'member')];
    }

    private function adminOnly(string $role, string $message): void
    {
        if (! in_array($role, ['super_admin', 'admin'], true)) {
            throw SiteException::forbidden('SITE_DELEGATE_PARTNER_ADMIN_ONLY', $message);
        }
    }

    private function actor(Request $request, string $grantNo): SiteActor
    {
        [$cid, $uid, $role] = $this->who($request);
        $g = $this->grants->forPartner($cid, $uid, $role, $grantNo);

        return DelegateAudit::partnerActor($request, $g, $uid);
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}

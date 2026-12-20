<?php

namespace App\Http\Middleware;

use App\Modules\Core\Services\PartnerDirectory;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 契约 §4 partner.context：放在 gateway.token 之后，解析「当前企业 → 主体、身份列表、企业内伙伴团队角色」，放进 request()->attributes：
 *   partner_subject       ?array  企业主体（PartnerDirectory::subjectByCompany 的形状）；不是伙伴为 null
 *   partner_subject_id    ?int
 *   partner_person        ?array  当前用户的自然人主体（Z3，company_id 为空的那种）；没有为 null
 *   partner_memberships   array   企业主体的全部身份（PartnerDirectory::memberships 的形状，含已终结的）
 *   partner_staff_roles   list<string>  ['SUPER_ADMIN','PARTNER_ADMIN','COOP_MANAGER','DELEGATE_STAFF','FINANCE'] 的子集
 * 本中间件不拦请求（不是伙伴也放行），各接口自己判断：用 PartnerContext::requireSubject / requireStaff。
 */
class PartnerContext
{
    public function __construct(private readonly PartnerDirectory $directory) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        $subject = $companyId > 0 ? $this->directory->subjectByCompany($companyId) : null;
        $request->attributes->set('partner_subject', $subject);
        $request->attributes->set('partner_subject_id', $subject['id'] ?? null);
        $request->attributes->set('partner_person', $userId > 0 ? $this->directory->subjectByUser($userId) : null);
        $request->attributes->set('partner_memberships', $subject ? $this->directory->memberships((int) $subject['id']) : []);

        // 超管以网关盖的 X-Company-Role 为准（staffRoles 会读当前请求的 role 头）；其余团队角色来自 pt_company_staff
        $roles = $companyId > 0 && $userId > 0 ? $this->directory->staffRoles($companyId, $userId) : [];
        $request->attributes->set('partner_staff_roles', $roles);

        return $next($request);
    }

    /** @return array<string, mixed> 当前企业的伙伴主体，没有就抛 PARTNER_NOT_FOUND */
    public static function requireSubject(Request $request): array
    {
        $s = $request->attributes->get('partner_subject');
        if (! is_array($s)) {
            throw \App\Support\PartnerException::notFound();
        }

        return $s;
    }

    /** 当前用户至少有其中一个团队角色（SUPER_ADMIN 视为全部），否则 STAFF_FORBIDDEN */
    public static function requireStaff(Request $request, string ...$roles): void
    {
        $have = (array) $request->attributes->get('partner_staff_roles', []);
        if (in_array('SUPER_ADMIN', $have, true)) {
            return;
        }
        if ($roles === [] ? $have !== [] : array_intersect($roles, $have) !== []) {
            return;
        }
        throw \App\Support\PartnerException::staffForbidden();
    }
}

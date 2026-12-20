<?php

namespace App\SiteDelegate\Http\Middleware;

use App\Site\Support\SiteAdminResolver;
use Illuminate\Http\Request;

/**
 * S1 site.admin（RequireSiteAdmin）的代建解析器（FD7：改用 S1 的正式钩子 `site.admin_resolvers`，不再覆盖别名）。
 *
 * S1 默认按 company-service 的成员等级判管理员——服务商员工不是客户企业的成员，问出来一定是 employee → 403，
 * 所以本解析器没挂上时代建请求一律 403（fail-closed）。这里只认 DelegateIdentity 在**同一个请求**里核验过、
 * 企业 / 用户都对得上的代建上下文：等级按 admin，操作者身份标成服务商（site_actor_type=partner、site_partner_id），
 * S1 的 SiteActor::fromRequest 据此记 side=delegate、built_by=partner:<id>。别的请求一律返回 null（交给 S1 默认判断）。
 */
class DelegateSiteAdmin implements SiteAdminResolver
{
    public function resolve(Request $request): ?array
    {
        $d = $request->attributes->get(DelegateIdentity::ATTR);
        if (! is_array($d) || ($d['verified'] ?? false) !== true) {
            return null;
        }
        if ((int) ($d['company_id'] ?? 0) <= 0 || (int) ($d['company_id'] ?? 0) !== (int) $request->attributes->get('company_id', -1)
            || (int) ($d['user_id'] ?? 0) <= 0 || (int) ($d['user_id'] ?? 0) !== (int) $request->attributes->get('user_id', -1)
            || (int) ($d['partner_subject_id'] ?? 0) <= 0) {
            return null;
        }

        return ['level' => 'admin', 'actor_type' => 'partner', 'partner_id' => (int) $d['partner_subject_id']];
    }
}

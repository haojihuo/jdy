<?php

namespace App\Site\Support;

use Illuminate\Http\Request;

/**
 * RequireSiteAdmin（site.admin）的正式扩展点（FD7 联调；替代 Q3 早先的别名覆盖）。
 *
 * 实现类在自己的 Provider 里打标签 `site.admin_resolvers`。RequireSiteAdmin 先依次问各解析器：
 *   - 返回 null    = 不认识这个请求，交给下一个解析器 / S1 默认判断（问 company-service 成员等级，只放 super_admin / admin）；
 *   - 返回数组     = 已由该包在**同一请求**里核验过的操作者身份，直接放行：
 *       ['level' => 'admin'|'super_admin', 'actor_type' => 'partner'|'platform', 'partner_id' => ?int, 'staff_id' => ?int]
 * 解析器必须 fail-closed：拿不准就返回 null（S1 默认判断对非成员一律 403）。
 */
interface SiteAdminResolver
{
    /** @return array{level: string, actor_type: string, partner_id?: int|null, staff_id?: int|null}|null */
    public function resolve(Request $request): ?array;
}

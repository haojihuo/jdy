<?php

namespace App\Http\Middleware;

use App\Site\Content\PlatformClient;
use App\Site\Support\SiteAdminResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 企业端：只有企业超管 / 管理员能管官网（27 §9「官网管理员」= 默认超管；一期按管理员等级）。等级问 company-service，问不到按 employee。
 *
 * 扩展点（FD7）：标签 `site.admin_resolvers` 下的 SiteAdminResolver 先判（如 Q3 代建：已核验的服务商 / 平台员工代客编辑），
 * 都返回 null 才走上面的默认判断。解析器抛异常按 null 处理（fail-closed）。
 */
class RequireSiteAdmin
{
    public const RESOLVER_TAG = 'site.admin_resolvers';

    private const ACTOR_TYPES = ['partner', 'platform'];

    public function __construct(private readonly PlatformClient $platform) {}

    public function handle(Request $request, Closure $next): Response
    {
        foreach (app()->tagged(self::RESOLVER_TAG) as $resolver) {
            if (! $resolver instanceof SiteAdminResolver) {
                continue;
            }
            try {
                $r = $resolver->resolve($request);
            } catch (Throwable) {
                $r = null;
            }
            if (is_array($r) && in_array($r['level'] ?? '', ['super_admin', 'admin'], true) && in_array($r['actor_type'] ?? '', self::ACTOR_TYPES, true)) {
                $request->attributes->set('level', (string) $r['level']);
                $request->attributes->set('site_actor_type', (string) $r['actor_type']);
                $request->attributes->set('site_partner_id', isset($r['partner_id']) ? (int) $r['partner_id'] : null);
                $request->attributes->set('site_staff_id', isset($r['staff_id']) ? (int) $r['staff_id'] : null);

                return $next($request);
            }
        }

        $level = $this->platform->permissionLevel((int) $request->attributes->get('company_id'), (int) $request->attributes->get('user_id'));
        if (! in_array($level, ['super_admin', 'admin'], true)) {
            return response()->json(['code' => 'SITE_ADMIN_ONLY', 'message' => '只有企业管理员可以管理官网', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }
        $request->attributes->set('level', $level);
        $request->attributes->set('site_actor_type', 'tenant');
        $request->attributes->set('site_partner_id', null);

        return $next($request);
    }
}

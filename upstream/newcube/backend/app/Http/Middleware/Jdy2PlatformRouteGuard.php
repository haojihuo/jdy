<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台 / 归属路由守卫（overlay 新增文件，审计 Z-010 ~ Z-012、Z-014、Z-075、Z-076、Z-079、Z-140、Z-143）。
 *
 * 上游网关对「平台级 / 跨企业」接口只校验了「已登录」。这里按「路径 + 方法」补上身份要求，不改上游路由和控制器：
 *
 *   路径（相对 api/v1/）                                   要求
 *   tenant-tests/*、各服务调试探针                          一律 404（联调用的，线上不该存在）
 *   role*、orders*、demo/*、orchestrate/*、metadata/*、
 *   forms/schemas*、flows/definitions、flows/instances     一律 404（遗留 / 演示接口，前端和各服务都不调；JDY2_GW_LEGACY_ROUTES=allow 可放开）
 *   org|weixin|admin-perm|member-menu-grants|ai-generator  解码后仍带 %（二次编码）、..、反斜杠 → 400；带 internal 段 → 404
 *                                                          唯一例外：GET org/internal/platform-users/{id}/profile（打印取填写人姓名），响应裁到只剩 display_name
 *                                                          （通配透传会把路径原样拼给下游，下游的 internal 路由不能从网关进）
 *   internal/platform-menu-templates                       带对内部口令，或（未开强制时）来自本机回环；否则 404
 *   users、users/{id}（users/menu 除外）                    默认对所有人 404；JDY2_GW_USERS_API=platform 时只放行平台企业超管
 *   platform/customers*、platform/contracts*               平台企业超管
 *   ops/config*                                            平台企业超管 / 管理员（W4 功能配置总览）
 *   ops/config-changes*                                    平台企业超管 / 管理员（Y5 配置变更单）
 *   ops/launch*                                            平台企业超管 / 管理员可看，只有超管能改（上线准备，product/32 C1）
 *   platform/customer-center*                              平台企业超管 / 管理员（W2 客户中心）
 *   platform/logs*                                         平台企业超管 / 管理员（X2 日志中心；企业端 tenant/logs* 由控制器按登录企业强制过滤）
 *   pages/admin*、survey/admin*                            平台企业超管 / 管理员（X5 自定义页面配置 + 平台模板；page / survey 服务再核一遍）
 *   ai-generator/platform-content*                         平台企业超管 / 管理员（X4 AI 内容库；ai-service 再核平台企业 + AI 管理员）
 *   ops/(me|2fa|staff|roles|permissions|sod|scopes)*       平台企业超管 / 管理员（Y1 员工与角色、本人、2FA；ops-service 再按员工 / 权限点判）
 *   website-admin*                                         平台企业超管 / 管理员（企业官网 S1 / S5；site-service 再核平台企业）
 *   以上每条规则都带 perm（权限点，Y1）：放行时写进请求属性 jdy2_ops_rule_perm，由 Jdy2OpsPerm（ops.perm）按 JDY2_OPS_RBAC_ENFORCE 判定
 *   POST companies                                         平台企业超管（普通用户建企业只走 /auth/create-enterprise）
 *   companies/ 下的任何写请求                              id 必须是规范的十进制正整数，否则 404；本企业超管改自己的企业，或平台企业超管；平台企业自身不可注销
 *   GET company-cert/applications、applications/{id}、
 *   POST applications/{id}/approve|reject                  平台企业超管
 *   其余已登录请求                                          企业被暂停时 403 COMPANY_SUSPENDED（auth/*、看套餐状态等除外）
 *
 * 取不到身份、或问不到「是不是平台企业」时，上面要求身份的路径一律拒绝（fail-closed）；
 * 不在表里的路径原样放行——所以即使本守卫排到了鉴权之前，也只会让表里的接口不可用并记 critical 日志，不会变成全站 403。
 *
 * JDY2_GW_PLATFORM_GUARD=log 时只记日志不拦截（灰度观察有没有正常调用方）；off 完全不介入。
 */
class Jdy2PlatformRouteGuard
{
    public const CODE_PLATFORM_ONLY = 'PLATFORM_ONLY';

    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('jdy2_guard.platform_guard', 'enforce');
        if ($mode === 'off') {
            return $next($request);
        }
        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $next($request);
        }

        $denied = $this->check($request, $path);
        if ($denied !== null) {
            Log::warning('jdy2_guard.platform_route_denied', [
                'mode' => $mode,
                'rule' => $denied['rule'],
                'method' => $request->method(),
                'path' => $request->path(),
                'company_id' => GatewayIdentity::companyId($request),
                'user_id' => GatewayIdentity::userId($request),
                'ip' => $request->ip(),
            ]);
            if ($mode === 'enforce') {
                return response()->json($denied['body'], $denied['status']);
            }
        }

        return $next($request);
    }

    /**
     * @return array{rule: string, status: int, body: array<string, mixed>}|null  null = 放行
     */
    private function check(Request $request, string $path): ?array
    {
        $method = strtoupper($request->method());
        $isRead = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        // 1) 联调 / 调试入口：不看身份，直接当不存在
        if (preg_match('#^tenant-tests(/|$)#', $path) === 1
            || preg_match('#(^|/)(tenant/self-crud-probe|tenant-crud-probe-fixed|provision-db)(/|$)#', $path) === 1) {
            return $this->notFound('debug_route');
        }

        // 2) 遗留接口
        if (config('jdy2_guard.legacy_routes', 'deny') === 'deny'
            && preg_match('#^(role|orders|demo|orchestrate|metadata|forms/schemas|flows/definitions|flows/instances)(/|$)#', $path) === 1) {
            return $this->notFound('legacy_route');
        }

        // 3) 通配透传入口：路径会被原样拼到下游 URL 上
        $wildcards = (array) config('jdy2_guard.wildcard_prefixes', []);
        if ($wildcards !== [] && GatewayIdentity::pathIn($path, $wildcards)) {
            // $path 已按路由层的规则解码一次；这时还带 % 的只能是二次编码（%2569nternal 解一次是 %69nternal，
            // 拼到下游 URL 上再解一次就成了 internal）。正常的中文路径段解码后不含 %，不受影响。
            if (str_contains($path, '%') || str_contains($path, '..') || str_contains($path, '\\')) {
                return ['rule' => 'wildcard_encoded_path', 'status' => 400, 'body' => ['code' => 'BAD_PATH', 'message' => '请求路径不合法']];
            }
            // 第二轮 R3-02：打印预览 / 导出要用这一条把单据创建人的 user_id 换成姓名，是前端的正常调用。
            // 只放行这一个确切的 GET；响应由 Jdy2GatewayResponseFilter 裁到只剩 display_name（原接口还带权限级别等档案）。
            $isDisplayNameLookup = $method === 'GET' && preg_match('#^org/internal/platform-users/[1-9]\d{0,17}/profile$#', $path) === 1;
            foreach (explode('/', strtolower($path)) as $i => $segment) {
                if ($i > 0 && $segment === 'internal' && ! $isDisplayNameLookup) {
                    return $this->notFound('wildcard_internal');
                }
            }
        }

        // 4) 内部菜单模板：公开路由，没有登录态可用，只能靠口令 / 来源
        if ($path === 'internal/platform-menu-templates') {
            return $this->checkInternalCaller($request);
        }

        // 下面都是要求身份的规则；先判断命中哪一条，再统一做身份检查
        $need = null;      // 'platform_super' | 'company_owner_or_platform'
        $targetCompanyId = 0;
        $rule = '';
        $perm = null;      // 平台后台 Y1：本规则对应的权限点（多个用 | = 任一）；细分见 config/jdy2_ops_perm.php，Jdy2OpsPerm 判定

        // users/menu 只豁免读（R1-10）；users 下其它任何写法、任何层级都算这组接口
        if (preg_match('#^users(/|$)#', $path) === 1 && ! ($path === 'users/menu' && $isRead)) {
            if (config('jdy2_guard.users_api', 'deny') !== 'platform') {
                return $this->notFound('users_api_closed');
            }
            $need = 'platform_super';
            $rule = 'users_api';
            $perm = 'ops:system:user:edit';
        } elseif (preg_match('#^platform/(customers|contracts)(/|$)#', $path) === 1) {
            $need = 'platform_super';
            $rule = 'platform_api';
            $perm = $isRead ? 'ops:customer:manage:view|ops:customer:contract:view' : 'ops:customer:followup:edit';
        } elseif ($path === 'companies' && ! $isRead) {
            $need = 'platform_super';
            $rule = 'companies_store';
            $perm = 'ops:customer:lifecycle:create';
        } elseif (! $isRead && preg_match('#^companies/(.+)$#', $path, $m) === 1) {
            // 第二轮 R1-01：上游路由 companies/{id} 没有数字约束，控制器参数是 int，PHP 会把 "3.0"、"3 "、"+3"、"3e0"
            // 都转成 3。所以这里不能只认纯数字：companies/ 下任何写请求都进归属检查，id 段不是规范的十进制正整数
            // （不能确认它指哪家企业）一律 404。上游在 companies/ 下没有别的写路由。
            $idSegment = $m[1];
            if (! ctype_digit($idSegment) || $idSegment[0] === '0' || strlen($idSegment) > 18) {
                return $this->notFound('companies_write_bad_id');
            }
            $need = 'company_owner_or_platform';
            $targetCompanyId = (int) $idSegment;
            $rule = 'companies_write';
            $perm = 'ops:customer:lifecycle:edit';
        } elseif (($isRead && $path === 'company-cert/applications')
            || preg_match('#^company-cert/applications/.+#', $path) === 1) {
            // applications/ 下面的一切（详情、approve、reject，以及任何变体写法）都是审核端的
            $need = 'platform_super';
            $rule = 'company_cert_audit';
            $perm = $isRead ? 'ops:customer:cert:view' : 'ops:customer:cert:approve';
        } elseif (preg_match('#^ops/config(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 W4：功能配置总览，平台企业超管 / 管理员（D3，同 BillingContext::isPlatformAdmin）
            $rule = 'ops_config';
            $perm = $isRead ? 'ops:system:config:view' : 'ops:system:config:edit';
        } elseif (preg_match('#^ops/launch(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 上线准备（product/32 C1）：能看的是平台企业超管 / 管理员；写只有超管，控制器再判
            $rule = 'launch_prep';
            $perm = $isRead ? 'ops:system:launch:view' : 'ops:system:launch:edit';
        } elseif (preg_match('#^ops/config-changes(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 Y5：配置变更单，平台企业超管 / 管理员（控制器再判；细分 approve 见 config/jdy2_ops_perm.php）
            $rule = 'config_changes';
            $perm = $isRead ? 'ops:system:change:view' : 'ops:system:change:create';
        } elseif (preg_match('#^platform/customer-center(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 W2：客户中心（custops），平台企业超管 / 管理员
            $rule = 'customer_center';
            $perm = $isRead ? 'ops:customer:center:view' : 'ops:customer:center:edit';
        } elseif (preg_match('#^platform/logs(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 X2：日志中心（log-service 查询桥 / 导出），平台企业超管 / 管理员
            $rule = 'log_center';
            $perm = $isRead ? 'ops:audit:log:view' : 'ops:audit:log:export';
        } elseif (preg_match('#^(pages|survey)/admin(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 X5：自定义页面配置 / 页面示例模板 / 问卷平台模板，平台企业超管 / 管理员
            $rule = 'page_admin';
            $perm = $isRead ? 'ops:system:page:view|ops:content:template:view' : 'ops:system:page:edit|ops:content:template:edit';
        } elseif (preg_match('#^ai-generator/platform-content(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 X4：AI 内容库（提示词 / 模式库 / 专家用量），平台企业超管 / 管理员；ai-service 再核平台企业 + AI 管理员
            $rule = 'ai_content';
            $perm = $isRead ? 'ops:ai:prompt:view' : 'ops:ai:prompt:edit';
        } elseif (preg_match('#^ops/(me|2fa|staff|roles|permissions|sod|scopes)(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 平台后台 Y1：员工与角色 / 本人 / 2FA（ops-service），平台企业超管 / 管理员；ops-service 再按员工与权限点判
            $rule = 'ops_staff';
            $perm = $isRead ? 'ops:system:staff:view' : 'ops:system:staff:edit';
        } elseif (preg_match('#^website-admin(/|$)#i', $path) === 1) {
            $need = 'platform_admin'; // 企业官网 S1：平台端（site-service website-admin/*），平台企业超管 / 管理员；细的权限点见 config/jdy2_ops_perm.php S5 段
            $rule = 'website_admin';
            $perm = $isRead ? 'ops:content:website:view' : 'ops:content:website-safety:edit';
        }
        if ($perm !== null) {
            $request->attributes->set('jdy2_ops_rule_perm', $perm); // Y1：给 Jdy2OpsPerm 用（表里有更细的以表为准）
        }

        if ($need === null) {
            return $this->checkSuspended($request, $path);
        }

        if (GatewayIdentity::orderBroken($request, 'platform_route_guard')) {
            return ['rule' => $rule.':order_broken', 'status' => 503, 'body' => ['code' => 'GUARD_UNAVAILABLE', 'message' => '服务暂不可用，请稍后重试']];
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($companyId <= 0 || $userId <= 0) {
            // 这些路由上游都挂了鉴权；走到这里说明路由表变了（比如被改成公开），按未登录拒绝
            return ['rule' => $rule.':no_identity', 'status' => 401, 'body' => ['code' => self::CODE_PLATFORM_ONLY, 'message' => '请先登录并进入企业']];
        }

        $isPlatform = GatewayIdentity::isPlatformCompany($companyId, $userId);
        if ($isPlatform === null) {
            return ['rule' => $rule.':snapshot_unavailable', 'status' => 503, 'body' => ['code' => 'GUARD_UNAVAILABLE', 'message' => '企业信息服务暂不可用，请稍后重试']];
        }
        if ($need === 'platform_admin') {
            return $isPlatform && \App\Support\Jdy2\BillingContext::isPlatformAdmin($request) ? $this->checkSuspended($request, $path) : $this->forbidden($rule, '该功能仅平台管理员可用');
        }
        $isSuper = GatewayIdentity::isSuperAdmin($companyId, $userId);

        if ($need === 'platform_super') {
            return $isPlatform && $isSuper ? $this->checkSuspended($request, $path) : $this->forbidden($rule, '该功能仅平台管理员可用');
        }

        // company_owner_or_platform
        if ($method === 'DELETE' && $isPlatform && $targetCompanyId === $companyId) {
            return $this->forbidden($rule.':platform_company', '平台企业不能注销');
        }
        if ($isSuper && ($isPlatform || $targetCompanyId === $companyId)) {
            return $this->checkSuspended($request, $path);
        }

        return $this->forbidden($rule, '只能由本企业的超级管理员操作');
    }

    /** @return array{rule: string, status: int, body: array<string, mixed>}|null */
    private function checkInternalCaller(Request $request): ?array
    {
        $expected = (string) config('jdy2_guard.internal_service_token', '');
        $given = (string) $request->header('X-Internal-Service-Token', '');
        if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
            return null;
        }
        if ((bool) config('jdy2_guard.internal_token_enforce', false)) {
            // 开了强制：口令没配也拒绝，不放行
            return $this->notFound('internal_token_required');
        }
        // 未开强制：company-service 直接打本机 8081，不经过 nginx，来源是回环地址；
        // 公网请求经 nginx 转进来，trustProxies 之后拿到的是真实来源，不会是回环。
        $ip = (string) $request->ip();
        if (in_array($ip, ['127.0.0.1', '::1'], true)) {
            if ($given === '') {
                Log::notice('jdy2_guard.internal_route_without_token', ['path' => $request->path()]);
            }

            return null;
        }

        return $this->notFound('internal_public_caller');
    }

    /** @return array{rule: string, status: int, body: array<string, mixed>}|null */
    private function checkSuspended(Request $request, string $path): ?array
    {
        if (config('jdy2_guard.suspended_guard', 'enforce') === 'off' || ! GatewayIdentity::authenticated($request)) {
            return null;
        }
        $status = (string) $request->attributes->get('company_status', 'active');
        if ($status === 'active' || $status === '' || GatewayIdentity::companyId($request) <= 0) {
            return null;
        }
        if (GatewayIdentity::pathIn($path, (array) config('jdy2_guard.suspended_allow', []))) {
            return null;
        }
        if (config('jdy2_guard.suspended_guard') === 'log') {
            Log::warning('jdy2_guard.suspended_company_request', ['path' => $request->path(), 'company_id' => GatewayIdentity::companyId($request)]);

            return null;
        }

        // 与上游 EnsureCompanyActive 同形，前端已有的提示直接复用
        return ['rule' => 'company_suspended', 'status' => 403, 'body' => [
            'message' => '该企业已被平台暂停服务，请联系平台管理员。',
            'error_code' => 'COMPANY_SUSPENDED',
        ]];
    }

    /** @return array{rule: string, status: int, body: array<string, mixed>} */
    private function notFound(string $rule): array
    {
        return ['rule' => $rule, 'status' => 404, 'body' => ['message' => 'Not Found']];
    }

    /** @return array{rule: string, status: int, body: array<string, mixed>} */
    private function forbidden(string $rule, string $message): array
    {
        return ['rule' => $rule, 'status' => 403, 'body' => ['code' => self::CODE_PLATFORM_ONLY, 'message' => $message]];
    }
}

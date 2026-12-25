<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\OpsDirectory;
use App\Support\Jdy2\OpsStepUp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台员工权限点判定（overlay 新增文件，平台后台 Y1；契约 product/24 F3 / F4，发布稿 product/admin-handoff/Y1-权限点.md §4 / §5）。
 * 别名 ops.perm；Jdy2OpsServiceProvider 挂进 api 组，并在 Router::$middlewarePriority 里排在 Jdy2PlatformRouteGuard 之后。
 *
 *  1. 只管平台企业的已登录请求（别的企业的平台接口请求，守卫 / 控制器早已拒绝）。
 *  2. 找权限点：路由自带 ops.perm:<点>（全局那一道跳过）→ config/jdy2_ops_perm.php 的 routes 第一条命中 → 守卫规则的 perm
 *     （请求属性 jdy2_ops_rule_perm）→ 路径落在 platform_prefixes 里却都没有 = unmapped。不是平台接口：不管。
 *  3. JDY2_OPS_RBAC_ENFORCE：off = 不判员工 / 权限点（按 platform_admin 现状）；shadow = 判了只记日志 jdy2_ops_perm.shadow_denied；
 *     on = 403（OPS_NOT_STAFF / OPS_STAFF_DISABLED / OPS_FORBIDDEN），问不到 ops-service = 503 OPS_UNAVAILABLE；unmapped 只放超级管理员。
 *     表里带 'enforce' => true 的行（契约 product/61 §3：应用市场的删除、处理伙伴商品、申诉）不看全局开关，一律按 on 判，并且：
 *       - 平台企业超级管理员（登录、平台企业、super_admin 都由网关自己查实）放行，哪怕还没登记成员工、或 ops-service 连不上（记日志）；
 *         例外：员工名单里明确是停用 / 离职 / 过期的，照样 403。
 *       - 其他人：有点才放行；ops-service 连不上一律 503，不放行。
 *  4. 2FA 凭证（X-Ops-Verify-Token，OpsStepUp 校验）：表里 'stepup' => 'always' 的写请求**任何模式**都要（JDY2_OPS_STEPUP_ENFORCE=off 是唯一的紧急关闭）；
 *     其余命中 L3 点（stepup_perms）的写请求按 JDY2_OPS_STEPUP_ENFORCE（shadow 只记 jdy2_ops_perm.stepup_missing；on = 428）。
 *     凭证必须是本人的（uid = 登录用户；已解析到员工时 sid 也要一致）。428 体 data.totp_enabled 告诉前端要不要先开启 2FA。
 *     没配 OPS_VERIFY_SECRET（2FA 未上线）时这一步只记日志 jdy2_ops_perm.stepup_unconfigured，不拦：各模块与 ops-service 自己 fail-closed。
 *  5. 放行时写请求属性：jdy2_ops_staff（staff_id / is_super / perms / scopes / name）、jdy2_ops_perm（本次的点）、
 *     jdy2_ops_verified（凭证有效时 = staff_id）。下游桥（custops 等）据此转发 X-Ops-Staff-Id / X-Ops-Verified / X-Ops-Scope。
 */
class Jdy2OpsPerm
{
    public const SELF = '@self';

    public const UNMAPPED = 'unmapped';

    public function handle(Request $request, Closure $next, ?string $perm = null): Response
    {
        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $next($request);
        }
        if ($perm === null && self::routeDeclares($request)) {
            return $next($request); // 路由自己声明了 ops.perm:<点>，交给那一道
        }
        $uid = GatewayIdentity::userId($request);
        $cid = GatewayIdentity::companyId($request);
        if ($uid <= 0 || $cid <= 0) {
            return $next($request);
        }
        $isRead = in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true);
        [$need, $always] = $perm !== null ? [$perm, false] : self::lookup($path, $isRead, $request);
        $enforce = $perm === null && (self::row($path, $isRead)['enforce'] ?? false) === true;
        if ($need === null) {
            return $next($request);
        }
        if (GatewayIdentity::isPlatformCompany($cid, $uid) !== true) {
            return $next($request);
        }

        $mode = $enforce ? 'on' : (string) config('jdy2_ops.enforce', 'shadow');
        $super = $enforce && BillingContext::companyRole($request) === BillingContext::ROLE_SUPER_ADMIN; // 平台企业上面已查实
        $stepMode = (string) config('jdy2_ops.stepup_enforce', 'shadow');
        $ctx = ['user_id' => $uid, 'method' => $request->getMethod(), 'path' => $path, 'perm' => $need];
        $request->attributes->set('jdy2_ops_perm', $need);

        $staff = null;
        if ($mode !== 'off') {
            $staff = OpsDirectory::resolve($request);
            if ($staff === null) {
                if ($super) {
                    Log::warning('jdy2_ops_perm.super_passed', $ctx + ['why' => 'unavailable']);
                } elseif ($mode === 'on') {
                    Log::error('jdy2_ops_perm.unavailable', $ctx);

                    return self::fail(503, 'OPS_UNAVAILABLE', '权限服务暂时不可用，请稍后再试', null);
                }
                if (! $super) {
                    Log::warning('jdy2_ops_perm.shadow_unavailable', $ctx);
                }
            } else {
                $deny = self::decide($staff, $need);
                if ($deny !== null && $super && $deny[1] !== 'OPS_STAFF_DISABLED') {
                    Log::info('jdy2_ops_perm.super_passed', $ctx + ['why' => $deny[1]]);
                    $deny = null;
                }
                if ($deny !== null) {
                    if ($mode === 'on') {
                        Log::warning('jdy2_ops_perm.denied', $ctx + ['code' => $deny[1], 'staff_id' => $staff['staff_id'] ?? null]);

                        return self::fail($deny[0], $deny[1], $deny[2], $deny[3]);
                    }
                    Log::warning('jdy2_ops_perm.shadow_denied', $ctx + ['code' => $deny[1], 'staff_id' => $staff['staff_id'] ?? null]);
                }
                if (($staff['is_staff'] ?? false) === true && ($staff['active'] ?? false) === true) {
                    $request->attributes->set('jdy2_ops_staff', [
                        'staff_id' => (int) $staff['staff_id'],
                        'name' => (string) ($staff['name'] ?? ''),
                        'is_super' => (bool) ($staff['is_super'] ?? false),
                        'perms' => $staff['perms'],
                        'scopes' => is_array($staff['scopes'] ?? null) ? $staff['scopes'] : [],
                    ]);
                }
            }
        }

        // 2FA 凭证
        $verified = OpsStepUp::verify($request);
        $attr = $request->attributes->get('jdy2_ops_staff');
        $sid = is_array($attr) ? (int) ($attr['staff_id'] ?? 0) : 0;
        if ($verified !== null && $sid > 0 && $verified['staff_id'] !== $sid) {
            $verified = null; // 不是这位员工的凭证
        }
        if ($verified !== null) {
            $request->attributes->set('jdy2_ops_verified', $verified['staff_id']);
        }
        if (! $isRead && $verified === null && $stepMode !== 'off' && (string) config('jdy2_ops.verify_secret', '') === '') {
            $stepMode = 'off'; // 没配 OPS_VERIFY_SECRET = 2FA 未上线：网关验不了任何凭证，不在这里拦（各模块 / ops-service 自己 fail-closed）
            Log::warning('jdy2_ops_perm.stepup_unconfigured', $ctx);
        }
        if (! $isRead && $verified === null && $stepMode !== 'off') {
            $l3 = $always || self::isL3($need, $staff);
            if ($l3 && ($always || $stepMode === 'on')) {
                Log::info('jdy2_ops_perm.stepup_required', $ctx + ['always' => $always]);
                $enabled = is_array($staff) ? (bool) ($staff['totp_enabled'] ?? false) : null;

                return self::fail(428, 'OPS_STEP_UP_REQUIRED', $enabled === false ? '这个操作需要二次验证：请先在「员工与角色 → 我的二次验证」开启' : '这个操作需要先完成二次验证（5 分钟内有效）',
                    ['totp_enabled' => $enabled, 'perm' => $need]);
            }
            if ($l3) {
                Log::warning('jdy2_ops_perm.stepup_missing', $ctx);
            }
        }

        return $next($request);
    }

    /**
     * @return array{0: ?string, 1: bool} [权限点（null = 不是平台接口）, 是否 stepup=always]
     */
    public static function lookup(string $path, bool $isRead, ?Request $request = null): array
    {
        $row = self::row($path, $isRead);
        if ($row !== null) {
            return [(string) $row['perm'], ($row['stepup'] ?? null) === 'always'];
        }
        $rulePerm = $request?->attributes->get('jdy2_ops_rule_perm');
        if (is_string($rulePerm) && $rulePerm !== '') {
            return [$rulePerm, false];
        }
        if (GatewayIdentity::pathIn($path, (array) config('jdy2_ops_perm.platform_prefixes', []))) {
            return [self::UNMAPPED, false];
        }

        return [null, false];
    }

    /** routes 表里第一条命中的行 */
    private static function row(string $path, bool $isRead): ?array
    {
        $method = $isRead ? 'R' : 'W';
        foreach ((array) config('jdy2_ops_perm.routes', []) as $row) {
            if (! is_array($row) || ! isset($row['p'], $row['perm'])) {
                continue;
            }
            $m = (string) ($row['m'] ?? '*');
            if ($m !== '*' && $m !== $method) {
                continue;
            }
            if (@preg_match('#^(?:'.$row['p'].')#i', $path) === 1) {
                return $row;
            }
        }

        return null;
    }

    /**
     * null = 放行；否则 [HTTP, code, message, data]。
     *
     * @param  array<string, mixed>  $staff
     * @return array{0: int, 1: string, 2: string, 3: mixed}|null
     */
    public static function decide(array $staff, string $need): ?array
    {
        if (($staff['is_staff'] ?? false) !== true) {
            return [403, 'OPS_NOT_STAFF', '你还不是平台员工，请联系超级管理员在「员工与角色」里添加', null];
        }
        if (($staff['active'] ?? false) !== true) {
            return [403, 'OPS_STAFF_DISABLED', '你的员工账号已停用、离职或过期', ['reason' => $staff['inactive_reason'] ?? null]];
        }
        if (($staff['is_super'] ?? false) === true || $need === self::SELF) {
            return null;
        }
        if ($need !== self::UNMAPPED) {
            $perms = (array) ($staff['perms'] ?? []);
            foreach (explode('|', $need) as $p) {
                if (in_array($p, $perms, true)) {
                    return null;
                }
            }
        }

        return [403, 'OPS_FORBIDDEN', '没有这个操作的权限', ['perm' => $need]];
    }

    /** @param array<string, mixed>|null $staff */
    private static function isL3(string $need, ?array $staff): bool
    {
        $l3 = is_array($staff) && is_array($staff['stepup_perms'] ?? null) && $staff['stepup_perms'] !== []
            ? $staff['stepup_perms'] : (array) config('jdy2_ops_perm.stepup_perms', []);
        foreach (explode('|', $need) as $p) {
            if (in_array($p, $l3, true)) {
                return true;
            }
        }

        return false;
    }

    private static function routeDeclares(Request $request): bool
    {
        $route = $request->route();
        if (! is_object($route) || ! method_exists($route, 'gatherMiddleware')) {
            return false;
        }
        foreach ((array) $route->gatherMiddleware() as $mw) {
            if (is_string($mw) && str_starts_with($mw, 'ops.perm:')) {
                return true;
            }
        }

        return false;
    }

    private static function fail(int $status, string $code, string $message, mixed $data): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}

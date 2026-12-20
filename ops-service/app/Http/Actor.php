<?php

namespace App\Http;

use App\Rbac\Directory;
use App\Support\OpsException;
use App\TwoFactor\VerifyToken;
use Illuminate\Http\Request;

/**
 * 当前操作人（网关转发来的平台企业用户）→ 员工画像。同一请求只算一次（请求属性 ops_actor）。
 * 平台企业超管：缺省不再自动登记（R18），只有全平台没有在职超管时才自动登记，见 Directory::enrollIfSuper。
 */
final class Actor
{
    /** @return array<string, mixed>|null 不是员工返回 null */
    public static function of(Request $request): ?array
    {
        if ($request->attributes->has('ops_actor')) {
            $a = $request->attributes->get('ops_actor');

            return is_array($a) ? $a : null;
        }
        $uid = self::userId($request);
        $staff = Directory::staffByUser($uid)
            ?? Directory::enrollIfSuper($uid, (int) $request->attributes->get('company_id', 0), (string) $request->attributes->get('company_role', 'member'),
                (string) $request->attributes->get('user_name', ''));
        $profile = $staff === null ? null : Directory::profile($staff);
        $request->attributes->set('ops_actor', $profile ?? false);
        if ($profile !== null) {
            $request->attributes->set('ops_actor_staff_id', $profile['staff_id']);
        }

        return $profile;
    }

    public static function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    /** @return array<string, mixed> 在职员工画像 */
    public static function requireStaff(Request $request): array
    {
        $a = self::of($request);
        if ($a === null) {
            throw new OpsException('OPS_NOT_STAFF', '你还不是平台员工，请联系超级管理员在「员工与角色」里添加', 403);
        }
        if (! $a['active']) {
            throw new OpsException('OPS_STAFF_DISABLED', '你的员工账号已停用、离职或过期', 403, ['reason' => $a['inactive_reason']]);
        }

        return $a;
    }

    /** 至少有其中一个点；返回在职员工画像 @return array<string, mixed> */
    public static function requirePerm(Request $request, string ...$any): array
    {
        $a = self::requireStaff($request);
        if ($a['is_super']) {
            return $a;
        }
        foreach ($any as $p) {
            if (in_array($p, $a['perms'], true)) {
                return $a;
            }
        }
        throw new OpsException('OPS_FORBIDDEN', '没有这个操作的权限', 403, ['perm' => implode('|', $any)]);
    }

    /** @param array<string, mixed> $a */
    public static function has(array $a, string $perm): bool
    {
        return $a['is_super'] || in_array($perm, $a['perms'], true);
    }

    /**
     * L3：要求本人 5 分钟内验过 TOTP（X-Ops-Verify-Token，网关透传）。OPS_STEPUP_ENFORCE=off 时跳过（紧急关闭）。
     *
     * @param  array<string, mixed>  $a
     */
    public static function requireStepUp(Request $request, array $a): void
    {
        if (config('ops.stepup_enforce', 'on') === 'off') {
            return;
        }
        $token = trim((string) $request->headers->get('X-Ops-Verify-Token', ''));
        $v = $token === '' ? null : VerifyToken::verify((string) config('ops.verify_secret', ''), $token, self::userId($request));
        if ($v === null || $v['sid'] !== $a['staff_id']) {
            throw new OpsException('OPS_STEP_UP_REQUIRED', $a['totp_enabled'] ? '这个操作需要先完成二次验证（5 分钟内有效）' : '这个操作需要二次验证：请先开启二次验证',
                428, ['totp_enabled' => $a['totp_enabled']]);
        }
    }
}

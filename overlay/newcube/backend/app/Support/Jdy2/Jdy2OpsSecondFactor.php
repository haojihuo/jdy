<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Throwable;

/**
 * 平台后台 Y5：L3 动作前的二次验证（overlay 新增文件；契约 product/24 F4；Y1 发布稿 admin-handoff/Y1-权限点.md §5）。
 *
 * 前端在动作请求上带短期凭证头 X-Ops-Verify-Token（config jdy2_config_changes.second_factor.header）。
 * 判定顺序（给出结论即返回；全部没有 = 拒绝，fail-closed，不存在「没接 2FA 就放行」的分支）：
 *   1. Y1 的 ops.perm 已验过凭证：请求属性 jdy2_ops_verified = staff_id（> 0）→ 通过；
 *   2. Y1 的网关校验类 App\Support\Jdy2\OpsStepUp 存在 → OpsStepUp::verify($request)（返回 ['staff_id','user_id','exp'] 或 null），
 *      user_id 必须是当前登录用户；
 *   3. 兼容桩：请求属性 ops_2fa_verified（true 通过 / false 否决）、容器绑定 'jdy2.ops.second_factor'
 *      （callable(Request, int $staffId, string $token): bool；测试与 Y1 未合入前的过渡）；
 *   4. 都没有 → OPS_2FA_UNAVAILABLE。
 * 凭证值只交给校验方，不记日志、不回显。
 */
final class Jdy2OpsSecondFactor
{
    public const BINDING = 'jdy2.ops.second_factor';

    public const STEPUP_CLASS = 'App\\Support\\Jdy2\\OpsStepUp';

    /** 有没有任何可用的校验方（目录接口给前端提示用） */
    public static function ready(Request $request): bool
    {
        return $request->attributes->has('jdy2_ops_verified') || class_exists(self::STEPUP_CLASS) || app()->bound(self::BINDING)
            || $request->attributes->has('ops_2fa_verified');
    }

    /** @return array{ok: bool, code: string, message: string} */
    public static function check(Request $request, int $staffId): array
    {
        $verified = $request->attributes->get('jdy2_ops_verified');
        if ((is_int($verified) || (is_string($verified) && ctype_digit($verified))) && (int) $verified > 0) {
            return self::pass();
        }
        $attr = $request->attributes->get('ops_2fa_verified');
        if ($attr === false) {
            return self::deny('OPS_2FA_REQUIRED', '请先完成二次验证（5 分钟内有效）');
        }
        if ($attr === true) {
            return self::pass();
        }
        $header = (string) config('jdy2_config_changes.second_factor.header', 'X-Ops-Verify-Token');
        $token = trim((string) $request->headers->get($header, ''));
        $stepUp = class_exists(self::STEPUP_CLASS) && is_callable([self::STEPUP_CLASS, 'verify']);
        if (! $stepUp && ! app()->bound(self::BINDING)) {
            return self::deny('OPS_2FA_UNAVAILABLE', '二次验证服务未就绪（平台员工与权限未上线），暂不能发起 L3 操作');
        }
        if ($token === '' || strlen($token) > 1024) {
            return self::deny('OPS_2FA_REQUIRED', '请先完成二次验证（5 分钟内有效）');
        }
        $ok = false;
        try {
            if ($stepUp) {
                $r = call_user_func([self::STEPUP_CLASS, 'verify'], $request);
                $uid = GatewayIdentity::userId($request);
                $ok = is_array($r) && (int) ($r['user_id'] ?? 0) > 0 && (int) $r['user_id'] === $uid;
            } else {
                $fn = app(self::BINDING);
                $ok = is_callable($fn) && $fn($request, $staffId, $token) === true;
            }
        } catch (Throwable) {
            $ok = false;
        }

        return $ok ? self::pass() : self::deny('OPS_2FA_REQUIRED', '二次验证无效或已过期，请重新验证');
    }

    /** @return array{ok: true, code: string, message: string} */
    private static function pass(): array
    {
        return ['ok' => true, 'code' => 'OK', 'message' => 'ok'];
    }

    /** @return array{ok: false, code: string, message: string} */
    private static function deny(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}

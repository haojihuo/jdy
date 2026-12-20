<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Y3 只读代查看：员工 2FA 校验（F4；凭证格式与头名按 product/admin-handoff/Y1-权限点.md §5）。
 * 发起 / 复核 / 进入代查看前调用。ok=true 时网关以 X-Ops-2fa-User / X-Ops-2fa-At 告诉 custops（custops 再核人与 5 分钟时效）；
 * 浏览器带来的同名头不会被转发（Jdy2SupportViewController 的下游头全部重拼）。
 *
 * 顺序（见 config/jdy2_support_view.php two_factor）：mode=off → 放行（仅开发）；请求属性 jdy2_ops_verified（Y1 ops.perm 已验）；
 * Y1 的 OpsStepUp::verify（类存在时）；本地 ovt1 HMAC；ops-service 内部口；都不可用 → 503 OPS_2FA_UNAVAILABLE（不会放行）。
 * 凭证值只拿来校验，不记日志、不回显。
 */
final class Jdy2SupportViewTwoFactor
{
    public const STEP_UP = 'OPS_STEP_UP_REQUIRED';

    /** @return array{ok: bool, status?: int, code?: string, message?: string, at?: int, staff_id?: int|null} */
    public static function verify(Request $request, int $userId): array
    {
        $cfg = (array) config('jdy2_support_view.two_factor', []);
        if (($cfg['mode'] ?? 'ops') === 'off') {
            Log::warning('jdy2_support_view.two_factor_off', ['user_id' => $userId, 'path' => $request->path()]);

            return ['ok' => true, 'at' => time(), 'staff_id' => null];
        }
        $verified = $request->attributes->get('jdy2_ops_verified');
        if (is_int($verified) && $verified > 0) {
            return ['ok' => true, 'at' => time(), 'staff_id' => $verified];
        }
        $token = trim((string) $request->headers->get((string) ($cfg['header'] ?? 'X-Ops-Verify-Token'), ''));
        if ($token === '' || strlen($token) > 1024) {
            return self::stepUp('代查看是敏感操作，请先完成二次验证（5 分钟内有效）');
        }

        $opsStepUp = 'App\\Support\\Jdy2\\OpsStepUp';
        // Y1 的 OpsStepUp 只在它的密钥（jdy2_ops.verify_secret）配了时才说了算；没配时它恒返回 null，退到下面本地 / ops-service 校验
        if (class_exists($opsStepUp) && method_exists($opsStepUp, 'verify') && (string) config('jdy2_ops.verify_secret', '') !== '') {
            try {
                $r = $opsStepUp::verify($request);
                if (is_array($r) && (int) ($r['user_id'] ?? 0) === $userId) {
                    return ['ok' => true, 'at' => time(), 'staff_id' => isset($r['staff_id']) ? (int) $r['staff_id'] : null];
                }

                return self::stepUp('二次验证已失效或不属于当前账号，请重新验证');
            } catch (Throwable) {
                // 退到下面的本地校验
            }
        }

        $secret = (string) ($cfg['verify_secret'] ?? '');
        if ($secret !== '') {
            $r = self::verifyLocal($token, $secret, $userId, (int) ($cfg['window'] ?? 300));

            return $r ?? self::stepUp('二次验证已失效或不属于当前账号，请重新验证');
        }

        $url = rtrim((string) ($cfg['ops_url'] ?? ''), '/');
        $internal = (string) ($cfg['ops_token'] ?? '');
        if ($url === '' || $internal === '') {
            return ['ok' => false, 'status' => 503, 'code' => 'OPS_2FA_UNAVAILABLE', 'message' => '二次验证服务尚未上线，暂不能发起代查看'];
        }
        try {
            $resp = Http::withHeaders(['Accept' => 'application/json', 'X-Ops-Internal-Token' => $internal])
                ->timeout(5)->connectTimeout(2)
                ->post($url.(string) ($cfg['verify_path'] ?? '/api/v1/internal/ops/2fa/check'), ['token' => $token, 'user_id' => $userId]);
        } catch (Throwable $e) {
            Log::warning('jdy2_support_view.two_factor_unreachable', ['error' => class_basename($e)]);

            return ['ok' => false, 'status' => 503, 'code' => 'OPS_2FA_UNAVAILABLE', 'message' => '二次验证服务暂时不可用，请稍后再试'];
        }
        $json = $resp->json();
        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [];
        if (! $resp->successful() || ($data['valid'] ?? false) !== true) {
            return self::stepUp('二次验证已失效或不属于当前账号，请重新验证');
        }

        return ['ok' => true, 'at' => time(), 'staff_id' => isset($data['staff_id']) ? (int) $data['staff_id'] : null];
    }

    /**
     * ovt1.<base64url(JSON{sid,uid,iat,exp,jti})>.<base64url(HMAC-SHA256(secret, "ovt1."+payload))>
     *
     * @return array{ok: true, at: int, staff_id: int|null}|null
     */
    public static function verifyLocal(string $token, string $secret, int $userId, int $window = 300): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'ovt1' || $parts[1] === '' || $parts[2] === '') {
            return null;
        }
        $expect = self::b64url(hash_hmac('sha256', 'ovt1.'.$parts[1], $secret, true));
        if (! hash_equals($expect, $parts[2])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $p = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($p)) {
            return null;
        }
        $now = time();
        $iat = (int) ($p['iat'] ?? 0);
        $exp = (int) ($p['exp'] ?? 0);
        if ($exp <= $now || $iat <= 0 || $exp - $iat > $window || $iat > $now + 30 || (int) ($p['uid'] ?? 0) !== $userId) {
            return null;
        }

        return ['ok' => true, 'at' => min($now, $iat), 'staff_id' => isset($p['sid']) ? (int) $p['sid'] : null];
    }

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** @return array{ok: false, status: int, code: string, message: string} */
    private static function stepUp(string $message): array
    {
        return ['ok' => false, 'status' => 428, 'code' => self::STEP_UP, 'message' => $message];
    }
}

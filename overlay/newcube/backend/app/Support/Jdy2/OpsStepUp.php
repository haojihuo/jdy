<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;

/**
 * 平台员工 2FA 凭证校验（overlay 新增文件，平台后台 Y1；发布稿 product/admin-handoff/Y1-权限点.md §5）。
 *
 *   ovt1.<base64url(JSON{sid,uid,iat,exp,jti})>.<base64url(HMAC-SHA256(secret, "ovt1."+payload))>
 * 规则与 ops-service App\TwoFactor\VerifyToken 一致：签名 hash_equals、exp > now、exp - iat ≤ 300、iat 不在未来、uid == 当前登录用户。
 * 凭证 5 分钟内可重复用；这里不落库、不记录凭证值。没配密钥（OPS_VERIFY_SECRET）→ 一律无效。
 */
final class OpsStepUp
{
    public const HEADER = 'X-Ops-Verify-Token';

    /** @return array{staff_id: int, user_id: int, exp: int}|null */
    public static function verify(Request $request): ?array
    {
        $memo = $request->attributes->get('jdy2_ops_stepup_memo');
        if (is_array($memo)) {
            return $memo['v'];
        }
        $token = trim((string) $request->headers->get((string) config('jdy2_ops.verify_header', self::HEADER), ''));
        $v = $token === '' ? null : self::check((string) config('jdy2_ops.verify_secret', ''), $token, GatewayIdentity::userId($request));
        $request->attributes->set('jdy2_ops_stepup_memo', ['v' => $v]);

        return $v;
    }

    /** @return array{staff_id: int, user_id: int, exp: int}|null */
    public static function check(string $secret, string $token, int $userId, ?int $now = null): ?array
    {
        $now ??= time();
        if ($secret === '' || $userId <= 0 || strlen($token) > 512) {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'ovt1' || $parts[1] === '' || $parts[2] === '') {
            return null;
        }
        $expect = rtrim(strtr(base64_encode(hash_hmac('sha256', 'ovt1.'.$parts[1], $secret, true)), '+/', '-_'), '=');
        if (! hash_equals($expect, $parts[2])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $p = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($p)) {
            return null;
        }
        foreach (['sid', 'uid', 'iat', 'exp'] as $k) {
            if (! isset($p[$k]) || ! is_int($p[$k])) {
                return null;
            }
        }
        if ($p['exp'] <= $now || $p['exp'] - $p['iat'] > 300 || $p['iat'] > $now + 60 || $p['uid'] !== $userId || $p['sid'] <= 0) {
            return null;
        }

        return ['staff_id' => $p['sid'], 'user_id' => $p['uid'], 'exp' => $p['exp']];
    }
}

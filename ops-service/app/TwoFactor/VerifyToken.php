<?php

namespace App\TwoFactor;

/**
 * 2FA 短期凭证（Y1-权限点.md §5）：
 *   ovt1.<base64url(JSON{sid,uid,iat,exp,jti})>.<base64url(HMAC-SHA256(secret, "ovt1."+payload))>
 * 网关（App\Support\Jdy2\OpsStepUp）用同一把 secret、同样的规则校验：签名 hash_equals、exp > now、exp - iat ≤ 300、uid == 当前登录用户。
 * 5 分钟内可重复使用（同一员工、同一登录用户）；不落库。
 */
final class VerifyToken
{
    public const PREFIX = 'ovt1';

    public const MAX_TTL = 300;

    /** @return array{token: string, exp: int, iat: int} */
    public static function issue(string $secret, int $staffId, int $userId, int $ttl = 300, ?int $now = null): array
    {
        $now ??= time();
        $ttl = max(1, min(self::MAX_TTL, $ttl));
        $payload = self::b64(json_encode(['sid' => $staffId, 'uid' => $userId, 'iat' => $now, 'exp' => $now + $ttl, 'jti' => bin2hex(random_bytes(8))], JSON_UNESCAPED_SLASHES));
        $sig = self::b64(hash_hmac('sha256', self::PREFIX.'.'.$payload, $secret, true));

        return ['token' => self::PREFIX.'.'.$payload.'.'.$sig, 'exp' => $now + $ttl, 'iat' => $now];
    }

    /**
     * @return array{sid: int, uid: int, iat: int, exp: int}|null
     */
    public static function verify(string $secret, string $token, int $userId, ?int $now = null): ?array
    {
        $now ??= time();
        if ($secret === '' || $userId <= 0 || strlen($token) > 512) {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX || $parts[1] === '' || $parts[2] === '') {
            return null;
        }
        $expect = self::b64(hash_hmac('sha256', self::PREFIX.'.'.$parts[1], $secret, true));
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
        if ($p['exp'] <= $now || $p['exp'] - $p['iat'] > self::MAX_TTL || $p['iat'] > $now + 60 || $p['uid'] !== $userId || $p['sid'] <= 0) {
            return null;
        }

        return ['sid' => $p['sid'], 'uid' => $p['uid'], 'iat' => $p['iat'], 'exp' => $p['exp']];
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}

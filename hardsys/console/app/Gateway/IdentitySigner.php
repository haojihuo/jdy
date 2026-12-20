<?php

namespace App\Gateway;

/**
 * 网关 → 沙箱的身份头签名（方案 §4.1「身份」）。
 *
 * 沙箱里的 base-kit 只信这几个头 + HMAC；没有签名或签名不对直接 401。
 * 签名覆盖 method + uri，拿着一次签名换路径重放也不行；ts 限定 sign_ttl 秒。
 *
 * 头清单（base-kit 侧 VerifyHsIdentity 必须与此一致）：
 *   X-HS-User X-HS-Company X-HS-Name(rawurlencode) X-HS-Level X-HS-Depts(逗号) X-HS-Primary-Dept X-HS-Ts X-HS-Sign
 */
final class IdentitySigner
{
    public const HEADERS = ['X-HS-User', 'X-HS-Company', 'X-HS-Name', 'X-HS-Level', 'X-HS-Depts', 'X-HS-Primary-Dept', 'X-HS-Ts', 'X-HS-Sign'];

    /**
     * @param  array{user_id:int, company_id:int, user_name:?string, level:string, dept_ids:list<int>, primary_dept_id:?int}  $identity
     * @return array<string, string>
     */
    public function headers(string $secret, array $identity, string $method, string $uri, ?int $ts = null): array
    {
        $ts ??= time();
        $h = [
            'X-HS-User' => (string) $identity['user_id'],
            'X-HS-Company' => (string) $identity['company_id'],
            'X-HS-Name' => rawurlencode((string) ($identity['user_name'] ?? '')),
            'X-HS-Level' => (string) $identity['level'],
            'X-HS-Depts' => implode(',', array_map('intval', $identity['dept_ids'] ?? [])),
            'X-HS-Primary-Dept' => (string) ($identity['primary_dept_id'] ?? ''),
            'X-HS-Ts' => (string) $ts,
        ];
        $h['X-HS-Sign'] = $this->sign($secret, $h, $method, $uri);

        return $h;
    }

    /** @param array<string, string> $h 不含 X-HS-Sign */
    public function sign(string $secret, array $h, string $method, string $uri): string
    {
        $payload = implode("\n", [
            strtoupper($method),
            $uri,
            $h['X-HS-Ts'] ?? '',
            $h['X-HS-User'] ?? '',
            $h['X-HS-Company'] ?? '',
            $h['X-HS-Name'] ?? '',
            $h['X-HS-Level'] ?? '',
            $h['X-HS-Depts'] ?? '',
            $h['X-HS-Primary-Dept'] ?? '',
        ]);

        return hash_hmac('sha256', $payload, $secret);
    }

    /** @param array<string, string> $h 含 X-HS-Sign */
    public function verify(string $secret, array $h, string $method, string $uri, int $ttl, ?int $now = null): bool
    {
        $now ??= time();
        $ts = (int) ($h['X-HS-Ts'] ?? 0);
        if ($ts <= 0 || abs($now - $ts) > $ttl) {
            return false;
        }
        $given = (string) ($h['X-HS-Sign'] ?? '');

        return $given !== '' && hash_equals($this->sign($secret, $h, $method, $uri), $given);
    }
}

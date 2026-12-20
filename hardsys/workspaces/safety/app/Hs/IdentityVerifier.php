<?php

namespace App\Hs;

use Illuminate\Http\Request;

/**
 * 校验网关签名身份头（与控制面 App\Gateway\IdentitySigner 同一算法；ai-locked）。
 * 签名覆盖 METHOD + 完整请求 URI（含 query）+ ts + 全部身份字段。
 */
final class IdentityVerifier
{
    public const HEADERS = ['X-HS-User', 'X-HS-Company', 'X-HS-Name', 'X-HS-Level', 'X-HS-Depts', 'X-HS-Primary-Dept', 'X-HS-Ts', 'X-HS-Sign'];

    public function __construct(private readonly string $secret, private readonly int $ttl) {}

    /** 校验并还原身份；失败返回 null（原因写进 $reason） */
    public function fromRequest(Request $request, ?string &$reason = null): ?Identity
    {
        if ($this->secret === '') {
            $reason = 'no_secret';

            return null;
        }
        $h = [];
        foreach (self::HEADERS as $name) {
            $v = $request->headers->get($name);
            if ($v === null && $name !== 'X-HS-Primary-Dept' && $name !== 'X-HS-Depts' && $name !== 'X-HS-Name') {
                $reason = 'missing_'.strtolower($name);

                return null;
            }
            $h[$name] = (string) ($v ?? '');
        }
        $ts = (int) $h['X-HS-Ts'];
        if ($ts <= 0 || abs(time() - $ts) > $this->ttl) {
            $reason = 'expired';

            return null;
        }
        // nginx proxy_pass 不带 URI 时原样转发 $request_uri，这里拿到的就是控制面签的那一串
        $uri = $request->getRequestUri();
        $expected = $this->sign($h, $request->getMethod(), $uri);
        if (! hash_equals($expected, $h['X-HS-Sign'])) {
            $reason = 'bad_sign';

            return null;
        }
        $level = $h['X-HS-Level'];
        if (! in_array($level, [Identity::LEVEL_SUPER, Identity::LEVEL_ADMIN, Identity::LEVEL_EMPLOYEE], true)) {
            $reason = 'bad_level';

            return null;
        }
        $depts = array_values(array_filter(array_map('intval', explode(',', $h['X-HS-Depts'])), fn ($d) => $d > 0));

        return new Identity(
            userId: (int) $h['X-HS-User'],
            companyId: (int) $h['X-HS-Company'],
            name: rawurldecode($h['X-HS-Name']),
            level: $level,
            deptIds: $depts,
            primaryDeptId: $h['X-HS-Primary-Dept'] !== '' ? (int) $h['X-HS-Primary-Dept'] : null,
        );
    }

    /** @param array<string, string> $h */
    public function sign(array $h, string $method, string $uri): string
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

        return hash_hmac('sha256', $payload, $this->secret);
    }

    /**
     * 测试 / 本地开发用：按身份签一组头。
     *
     * @return array<string, string>
     */
    public function headersFor(Identity $id, string $method, string $uri, ?int $ts = null): array
    {
        $h = [
            'X-HS-User' => (string) $id->userId,
            'X-HS-Company' => (string) $id->companyId,
            'X-HS-Name' => rawurlencode($id->name),
            'X-HS-Level' => $id->level,
            'X-HS-Depts' => implode(',', $id->deptIds),
            'X-HS-Primary-Dept' => (string) ($id->primaryDeptId ?? ''),
            'X-HS-Ts' => (string) ($ts ?? time()),
        ];
        $h['X-HS-Sign'] = $this->sign($h, $method, $uri);

        return $h;
    }
}

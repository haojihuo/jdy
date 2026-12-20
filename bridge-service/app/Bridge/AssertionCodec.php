<?php

namespace App\Bridge;

use App\Models\BridgeJti;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * 60 秒一次性 HS256 assertion（JWT）。手写编解码，不依赖第三方包；只认 alg=HS256。
 *
 *  - verify()：验签 → iss / aud → exp / iat（允许 leeway 秒时钟偏差，exp - iat ≤ max_lifetime）→ jti 落 bridge_jti 去重
 *  - sign()  ：iss = self_code，aud = peer_code，exp = iat + ttl，jti 随机
 */
final class AssertionCodec
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttl,
        private readonly int $maxLifetime,
        private readonly int $leeway,
    ) {}

    /** @param array<string, mixed> $claims */
    public function sign(array $claims, ?string $secret = null): string
    {
        $now = time();
        $claims = $claims + [
            'iat' => $now,
            'nbf' => $now - 5,
            'exp' => $now + max(10, $this->ttl),
            'jti' => (string) Str::uuid(),
        ];
        $header = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
        $payload = self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $sig = self::b64(hash_hmac('sha256', $header.'.'.$payload, $secret ?? $this->secret, true));

        return $header.'.'.$payload.'.'.$sig;
    }

    /**
     * 只验签与结构，不查 jti（给测试 / 排障用）。
     *
     * @return array<string, mixed> claims
     *
     * @throws BridgeException
     */
    public function decode(string $jwt, ?string $secret = null): array
    {
        $secret ??= $this->secret;
        if ($secret === '') {
            throw new BridgeException('BRIDGE_NOT_CONFIGURED', '桥未配置密钥', 503);
        }
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            throw BridgeException::unauthorized('ASSERTION_INVALID', '凭证格式不正确');
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::unb64($h) ?: '', true);
        if (! is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            throw BridgeException::unauthorized('ASSERTION_INVALID', '凭证算法不支持');
        }
        $expected = self::b64(hash_hmac('sha256', $h.'.'.$p, $secret, true));
        if (! hash_equals($expected, $s)) {
            throw BridgeException::unauthorized('ASSERTION_BAD_SIGNATURE', '凭证签名不正确');
        }
        $claims = json_decode(self::unb64($p) ?: '', true);
        if (! is_array($claims)) {
            throw BridgeException::unauthorized('ASSERTION_INVALID', '凭证内容不正确');
        }

        return $claims;
    }

    /**
     * 完整校验（含 jti 去重）。
     *
     * @return array<string, mixed> claims
     *
     * @throws BridgeException
     */
    public function verify(string $jwt, string $expectedIss, string $expectedAud): array
    {
        $claims = $this->decode($jwt);
        $now = time();

        if (($claims['iss'] ?? null) !== $expectedIss) {
            throw BridgeException::unauthorized('ASSERTION_ISS_MISMATCH', '凭证签发方不正确');
        }
        $aud = $claims['aud'] ?? null;
        $audOk = is_array($aud) ? in_array($expectedAud, $aud, true) : $aud === $expectedAud;
        if (! $audOk) {
            throw BridgeException::unauthorized('ASSERTION_AUD_MISMATCH', '凭证不是签给本系统的');
        }
        $exp = isset($claims['exp']) && is_numeric($claims['exp']) ? (int) $claims['exp'] : 0;
        $iat = isset($claims['iat']) && is_numeric($claims['iat']) ? (int) $claims['iat'] : 0;
        if ($exp <= 0 || $exp + $this->leeway < $now) {
            throw BridgeException::unauthorized('ASSERTION_EXPIRED', '凭证已过期，请回到原系统重新进入');
        }
        if ($iat > 0 && $iat - $this->leeway > $now) {
            throw BridgeException::unauthorized('ASSERTION_NOT_YET_VALID', '凭证时间异常（时钟不同步）');
        }
        if ($iat > 0 && $exp - $iat > $this->maxLifetime) {
            throw BridgeException::unauthorized('ASSERTION_LIFETIME_TOO_LONG', '凭证有效期超出允许范围');
        }
        if (isset($claims['nbf']) && is_numeric($claims['nbf']) && (int) $claims['nbf'] - $this->leeway > $now) {
            throw BridgeException::unauthorized('ASSERTION_NOT_YET_VALID', '凭证尚未生效');
        }
        $jti = isset($claims['jti']) ? trim((string) $claims['jti']) : '';
        if ($jti === '') {
            throw BridgeException::unauthorized('ASSERTION_INVALID', '凭证缺少 jti');
        }
        $this->consumeJti($jti, (string) $expectedIss, $exp + $this->leeway);

        return $claims;
    }

    /** jti 一次性：插入唯一键失败即重放 */
    private function consumeJti(string $jti, string $iss, int $expiresAtTs): void
    {
        try {
            BridgeJti::query()->create([
                'jti' => substr($jti, 0, 128),
                'iss' => substr($iss, 0, 64),
                'expires_at' => date('Y-m-d H:i:s', $expiresAtTs),
                'created_at' => now(),
            ]);
        } catch (QueryException $e) {
            throw BridgeException::unauthorized('ASSERTION_REPLAYED', '凭证已被使用，请回到原系统重新进入');
        }
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64(string $enc): string|false
    {
        $pad = strlen($enc) % 4;
        if ($pad > 0) {
            $enc .= str_repeat('=', 4 - $pad);
        }

        return base64_decode(strtr($enc, '-_', '+/'), true);
    }
}

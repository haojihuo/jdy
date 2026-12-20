<?php

namespace Tests\Unit;

use App\TwoFactor\Totp;
use App\TwoFactor\VerifyToken;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    /** RFC 6238 附录 B（SHA1，密钥 "12345678901234567890"），取后 6 位 */
    public function test_rfc6238_vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037'] as $t => $code) {
            $this->assertSame($code, Totp::code($secret, Totp::step($t)), "t=$t");
        }
    }

    public function test_base32_roundtrip_and_window_and_replay(): void
    {
        $bin = random_bytes(20);
        $this->assertSame($bin, Totp::base32Decode(Totp::base32Encode($bin)));
        $s = Totp::newSecret();
        $t = 1_700_000_000;
        $prev = Totp::code($s, Totp::step($t) - 1);
        $this->assertSame(Totp::step($t) - 1, Totp::match($s, $prev, 1, $t));
        $this->assertNull(Totp::match($s, Totp::code($s, Totp::step($t) - 2), 1, $t), '超出窗口');
        $this->assertNull(Totp::match($s, $prev, 1, $t, Totp::step($t) - 1), '同一步不能重用');
        $this->assertNull(Totp::match($s, 'abcdef', 1, $t));
        $this->assertNull(Totp::match('', '123456', 1, $t));
    }

    public function test_otpauth_uri(): void
    {
        $u = Totp::uri('ABCDEF', 'staff-3', 'jdy2 平台');
        $this->assertStringStartsWith('otpauth://totp/jdy2%20%E5%B9%B3%E5%8F%B0:staff-3?secret=ABCDEF', $u);
    }

    public function test_verify_token(): void
    {
        $now = 1_800_000_000;
        $t = VerifyToken::issue('k1', 3, 5, 300, $now)['token'];
        $this->assertStringStartsWith('ovt1.', $t);
        $this->assertSame(['sid' => 3, 'uid' => 5, 'iat' => $now, 'exp' => $now + 300], VerifyToken::verify('k1', $t, 5, $now + 10));
        $this->assertNull(VerifyToken::verify('k1', $t, 6, $now + 10), '别的用户');
        $this->assertNull(VerifyToken::verify('k2', $t, 5, $now + 10), '密钥不对');
        $this->assertNull(VerifyToken::verify('k1', $t, 5, $now + 300), '过期');
        $this->assertNull(VerifyToken::verify('', $t, 5, $now), '没配密钥');
        [$p, $b, $sig] = explode('.', $t);
        $forged = $p.'.'.rtrim(strtr(base64_encode(json_encode(['sid' => 1, 'uid' => 5, 'iat' => $now, 'exp' => $now + 300, 'jti' => 'x'])), '+/', '-_'), '=').'.'.$sig;
        $this->assertNull(VerifyToken::verify('k1', $forged, 5, $now), '改了内容签名不对');
        // 有效期超过 300 秒的（即使签名对）也不认
        $long = 'ovt1.'.rtrim(strtr(base64_encode(json_encode(['sid' => 3, 'uid' => 5, 'iat' => $now, 'exp' => $now + 3600, 'jti' => 'x'])), '+/', '-_'), '=');
        $long .= '.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $long, 'k1', true)), '+/', '-_'), '=');
        $this->assertNull(VerifyToken::verify('k1', $long, 5, $now + 10));
        $this->assertNull(VerifyToken::verify('k1', 'ovt1.x', 5, $now));
    }
}

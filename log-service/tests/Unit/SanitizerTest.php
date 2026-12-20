<?php

namespace Tests\Unit;

use App\Log\Sanitizer;
use PHPUnit\Framework\TestCase;

class SanitizerTest extends TestCase
{
    public function test_mobiles_masked_in_text_but_not_inside_longer_numbers(): void
    {
        $this->assertSame('打给 138****5678 或 139****1111', Sanitizer::maskMobiles('打给 13812345678 或 +86 13900001111'));
        $this->assertSame('订单 2026121381234567800', Sanitizer::maskMobiles('订单 2026121381234567800'));
        $this->assertSame('138****5678', Sanitizer::maskMobiles('8613812345678'));
    }

    public function test_secret_keys(): void
    {
        foreach (['password', 'Password', 'new_password', 'pwd', 'access_token', 'Authorization', 'cookie', 'sms_code', 'verify_code', 'code', 'captcha', 'api_key', 'id_card', 'bank_account', 'client_secret', 'ticket', 'sign'] as $k) {
            $this->assertTrue(Sanitizer::isSecretKey($k), $k);
        }
        foreach (['error_code', 'status_code', 'name', 'mobile', 'company_id', 'plan_code', 'design'] as $k) {
            $this->assertFalse(Sanitizer::isSecretKey($k), $k);
        }
    }

    public function test_structure_and_json_limits(): void
    {
        $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => ['h' => 1]]]]]]]];
        $this->assertStringContainsString('[TRUNCATED]', (string) Sanitizer::json($deep));
        $big = ['x' => str_repeat('好', 900), 'y' => str_repeat('a', 900)];
        $many = [];
        for ($i = 0; $i < 30; $i++) {
            $many['k'.$i] = $big;
        }
        $this->assertSame(['_truncated' => true], array_intersect_key(json_decode((string) Sanitizer::json($many), true), ['_truncated' => 1]));
        $this->assertNull(Sanitizer::json([]));
        $this->assertSame('{"value":"abc"}', Sanitizer::json('abc'));
    }

    public function test_text(): void
    {
        $this->assertNull(Sanitizer::text('   ', 10));
        $this->assertNull(Sanitizer::text(['a'], 10));
        $this->assertSame('ab', Sanitizer::text("a\x00b", 10));
        $this->assertSame('abc', Sanitizer::text('abcdef', 3));
        $this->assertSame('Bearer [REDACTED] x', Sanitizer::text('Bearer eyJhbGciOi.x.y x', 100));
    }

    public function test_accounts(): void
    {
        $this->assertSame('138****5678', Sanitizer::maskAccount('13812345678'));
        $this->assertSame('138****5678', Sanitizer::maskAccount('+8613812345678'));
        $this->assertSame('138****5678', Sanitizer::maskAccount('+86 138-1234-5678'));
        $this->assertSame(Sanitizer::canonicalAccount('13812345678'), Sanitizer::canonicalAccount(' +86 138 1234 5678 '));
        $this->assertSame('a***@example.com', Sanitizer::maskAccount('alice@example.com'));
        $this->assertSame('a***n', Sanitizer::maskAccount('admin'));
        $this->assertSame('***', Sanitizer::maskAccount('ab'));
        $this->assertSame(Sanitizer::accountHash('13812345678', 'k'), Sanitizer::accountHash(' +8613812345678 ', 'k'));
        $this->assertSame(Sanitizer::accountHash('Admin', 'k'), Sanitizer::accountHash('admin', 'k'));
        $this->assertNotSame(Sanitizer::accountHash('admin', 'k'), Sanitizer::accountHash('admin', 'k2'));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', Sanitizer::accountHash('x', 'k'));
    }
}

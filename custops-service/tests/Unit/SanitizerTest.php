<?php

namespace Tests\Unit;

use App\Support\Sanitizer;
use PHPUnit\Framework\TestCase;

class SanitizerTest extends TestCase
{
    public function test_drops_secret_and_personal_keys_but_keeps_counts(): void
    {
        $in = [
            'tokens' => 9000, 'passed' => 3, 'api_token' => 'x', 'apiKey' => 'x', 'access-key' => 'x', 'password' => 'x', 'db_pass' => 'x',
            'mobile' => '13812345678', 'contact_phone' => '1', 'email' => 'a@b.c', 'id_card' => '1', 'connection_string' => 'mysql://',
            'nested' => [['user_id' => 5, 'note' => '联系 13912345678 或 021-12345678', 'secret' => 'x']],
        ];
        $out = Sanitizer::clean($in);
        $this->assertSame(['tokens', 'passed', 'nested'], array_keys($out));
        $this->assertSame(['user_id' => 5, 'note' => '联系 139****5678 或 021-12345678'], $out['nested'][0]);
    }

    public function test_does_not_mask_longer_digit_runs(): void
    {
        $this->assertSame('订单 2026120813812345678', Sanitizer::maskMobile('订单 2026120813812345678'));
        $this->assertSame('138****5678', Sanitizer::maskMobile('13812345678'));
    }
}

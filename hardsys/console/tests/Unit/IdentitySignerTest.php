<?php

namespace Tests\Unit;

use App\Gateway\IdentitySigner;
use Tests\TestCase;

class IdentitySignerTest extends TestCase
{
    private array $id = ['user_id' => 42, 'company_id' => 7, 'user_name' => '张 三', 'level' => 'employee', 'dept_ids' => [3, 5], 'primary_dept_id' => 3];

    public function test_sign_and_verify_roundtrip(): void
    {
        $s = new IdentitySigner;
        $h = $s->headers('secret', $this->id, 'get', '/hs/safety/api/hazards?page=1', 1000);
        $this->assertSame('42', $h['X-HS-User']);
        $this->assertSame('3,5', $h['X-HS-Depts']);
        $this->assertSame(rawurlencode('张 三'), $h['X-HS-Name']);
        $this->assertTrue($s->verify('secret', $h, 'GET', '/hs/safety/api/hazards?page=1', 300, 1100));
    }

    public function test_tampering_or_replay_fails(): void
    {
        $s = new IdentitySigner;
        $h = $s->headers('secret', $this->id, 'GET', '/hs/safety/api/hazards', 1000);
        $this->assertFalse($s->verify('other', $h, 'GET', '/hs/safety/api/hazards', 300, 1000), '密钥不同');
        $this->assertFalse($s->verify('secret', $h, 'POST', '/hs/safety/api/hazards', 300, 1000), '换方法');
        $this->assertFalse($s->verify('secret', $h, 'GET', '/hs/safety/api/hazards/1', 300, 1000), '换路径');
        $this->assertFalse($s->verify('secret', $h, 'GET', '/hs/safety/api/hazards', 300, 1400), '过期');
        $h2 = $h;
        $h2['X-HS-Level'] = 'super_admin';
        $this->assertFalse($s->verify('secret', $h2, 'GET', '/hs/safety/api/hazards', 300, 1000), '改等级');
        $h3 = $h;
        unset($h3['X-HS-Sign']);
        $this->assertFalse($s->verify('secret', $h3, 'GET', '/hs/safety/api/hazards', 300, 1000), '没签名');
    }
}

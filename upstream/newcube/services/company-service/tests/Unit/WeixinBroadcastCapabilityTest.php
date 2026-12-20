<?php

namespace Tests\Unit;

use App\Domain\Weixin\WeixinBroadcastCapabilityService;
use App\Domain\Weixin\WeixinOfficialAccountClient;
use PHPUnit\Framework\TestCase;

class WeixinBroadcastCapabilityTest extends TestCase
{
    public function test_humanize_maps_48001_and_quota(): void
    {
        $service = new WeixinBroadcastCapabilityService(
            $this->createMock(WeixinOfficialAccountClient::class)
        );

        $msg48001 = $service->humanize('?????????api unauthorized (errcode=48001)');
        $this->assertStringContainsString('48001', $msg48001);
        $this->assertStringContainsString("\u{6743}\u{9650}", $msg48001);

        $msgQuota = $service->humanize('???????out of response count limit (errcode=45028)');
        $this->assertStringContainsString('45028', $msgQuota);
        $this->assertStringContainsString("\u{989d}\u{5ea6}", $msgQuota);
    }

    public function test_is_unauthorized_detects_errcode(): void
    {
        $service = new WeixinBroadcastCapabilityService(
            $this->createMock(WeixinOfficialAccountClient::class)
        );

        $this->assertTrue($service->isUnauthorizedError('fail (errcode=48001)'));
        $this->assertTrue($service->isUnauthorizedError('api unauthorized'));
        $this->assertFalse($service->isUnauthorizedError('fail (errcode=40007)'));
    }
}

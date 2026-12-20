<?php

namespace Tests\Unit;

use App\Domain\Weixin\WeixinOpsLogger;
use PHPUnit\Framework\TestCase;

class WeixinOpsLoggerTest extends TestCase
{
    public function test_mask_openid(): void
    {
        $this->assertNull(WeixinOpsLogger::maskOpenid(''));
        $this->assertSame('oABC****WXYZ', WeixinOpsLogger::maskOpenid('oABCDEFGHJKLMNWXYZ'));
        $this->assertSame('****id', WeixinOpsLogger::maskOpenid('openid'));
    }

    public function test_context_masks_openid_and_extracts_errcode(): void
    {
        $ctx = WeixinOpsLogger::context(12, [
            'openid' => 'oABCDEFGHJKLMNWXYZ',
            'error' => 'uploadnews failed: api unauthorized (errcode=48001)',
            'push_id' => 9,
        ]);

        $this->assertSame(12, $ctx['company_id']);
        $this->assertSame(12, $ctx['cid']);
        $this->assertSame('oABC****WXYZ', $ctx['openid_masked']);
        $this->assertArrayNotHasKey('openid', $ctx);
        $this->assertSame(48001, $ctx['errcode']);
        $this->assertSame(9, $ctx['push_id']);
    }
}

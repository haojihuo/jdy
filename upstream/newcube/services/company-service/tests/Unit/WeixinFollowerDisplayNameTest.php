<?php

namespace Tests\Unit;

use App\Domain\Weixin\WeixinFollowerService;
use PHPUnit\Framework\TestCase;

class WeixinFollowerDisplayNameTest extends TestCase
{
    public function test_prefers_member_then_remark_then_nickname_then_fallback(): void
    {
        $this->assertSame(
            "\u{5f20}\u{4e09}",
            WeixinFollowerService::displayName('nick', 'remark', 'oABCDEFG1234', "\u{5f20}\u{4e09}")
        );
        $this->assertSame(
            'remark',
            WeixinFollowerService::displayName('nick', 'remark', 'oABCDEFG1234')
        );
        $this->assertSame(
            'nick',
            WeixinFollowerService::displayName('nick', null, 'oABCDEFG1234')
        );
        $this->assertSame(
            "\u{5fae}\u{4fe1}\u{7528}\u{6237}\u{00b7}1234",
            WeixinFollowerService::displayName(null, null, 'oABCDEFG1234')
        );
        $this->assertSame(
            "\u{5fae}\u{4fe1}\u{7528}\u{6237}\u{00b7}oid",
            WeixinFollowerService::displayName('', '', 'oid')
        );
    }
}

<?php

namespace Tests\Unit;

use App\Domain\Auth\AuthConstants;
use PHPUnit\Framework\TestCase;

class AuthClientTest extends TestCase
{
    public function test_session_token_name_and_round_trip(): void
    {
        $this->assertSame('auth:pc', AuthConstants::sessionTokenName(AuthConstants::AUTH_CLIENT_PC));
        $this->assertSame('prelogin:h5', AuthConstants::sessionTokenName(AuthConstants::AUTH_CLIENT_H5, true));
        $this->assertSame('auth:wechat_oa', AuthConstants::sessionTokenName(AuthConstants::AUTH_CLIENT_WECHAT_OA));
        $this->assertSame(
            AuthConstants::AUTH_CLIENT_WECHAT_OA,
            AuthConstants::clientFromSessionTokenName('auth:wechat_oa'),
        );
        $this->assertSame(AuthConstants::AUTH_CLIENT_PC, AuthConstants::clientFromSessionTokenName('auth'));
    }

    public function test_guess_client_from_user_agent(): void
    {
        $this->assertSame(AuthConstants::AUTH_CLIENT_PC, AuthConstants::guessClientFromUserAgent(null));
        $this->assertSame(
            AuthConstants::AUTH_CLIENT_PC,
            AuthConstants::guessClientFromUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0'),
        );
        $this->assertSame(
            AuthConstants::AUTH_CLIENT_H5,
            AuthConstants::guessClientFromUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)'),
        );
        $this->assertSame(
            AuthConstants::AUTH_CLIENT_H5,
            AuthConstants::guessClientFromUserAgent('Mozilla/5.0 (Linux; Android 13) MicroMessenger/8.0.0'),
        );
    }
}

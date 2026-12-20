<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * K 包：沙箱销毁后 partner-service 调 POST sandbox-grants/{id}/revoke，installer 转给授权助手 revoke。
 * 用一个假的助手脚本代替 sudo /opt/jdy2/bin/jdy2-sandbox-grant，只验证参数和错误映射。
 */
final class SandboxRevokeTest extends TestCase
{
    private string $bin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bin = tempnam(sys_get_temp_dir(), 'grant');
        file_put_contents($this->bin, "#!/bin/sh\necho \"\$1 \$2\" >> \"\$0.log\"\n[ \"\$2\" = 99 ] && exit 2\necho OK\n");
        chmod($this->bin, 0755);
        config(['installer.sandbox_grant_command' => $this->bin]);
    }

    protected function tearDown(): void
    {
        @unlink($this->bin);
        @unlink($this->bin.'.log');
        parent::tearDown();
    }

    public function test_revoke_calls_helper_and_needs_token(): void
    {
        $this->postJson('/api/v1/internal/installer/sandbox-grants/7/revoke')->assertStatus(403);
        $this->postJson('/api/v1/internal/installer/sandbox-grants/7/revoke', [], $this->token())->assertOk()->assertJsonPath('data.revoked', true);
        $this->assertSame("revoke 7\n", file_get_contents($this->bin.'.log'));
        $this->postJson('/api/v1/internal/installer/sandbox-grants/99/revoke', [], $this->token())->assertStatus(409)->assertJsonPath('code', 'SANDBOX_GRANT_FAILED');
    }
}

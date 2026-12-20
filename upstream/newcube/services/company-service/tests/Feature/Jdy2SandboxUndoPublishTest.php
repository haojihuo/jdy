<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（委托第二批 W1；XB2 改）：删表单发布配置内部口的口令闸与入参。
 * XB2（RB2 P1-2）：只认 installer 专用口令 X-Installer-Undo-Token + X-Service-Name=installer-service，公共口令不再放行。
 * 删除本身在真实服务 + 临时库上验证：installer-service/tests/RealEnv/run.sh。
 */
class Jdy2SandboxUndoPublishTest extends TestCase
{
    private const PATH = '/api/v1/internal/jdy2/form-publish/1/2';

    private const OK = ['X-Installer-Undo-Token' => 'utok', 'X-Service-Name' => 'installer-service'];

    public function test_rejects_without_or_with_wrong_token(): void
    {
        config(['jdy2.installer_undo_token' => 'utok', 'services.internal.token' => 'itok']);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1'])->deleteJson(self::PATH)->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => 'nope', 'X-Service-Name' => 'installer-service'])->deleteJson(self::PATH)->assertStatus(403);
        // 全平台共享的公共口令不再放行
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Internal-Service-Token' => 'itok', 'X-Service-Name' => 'installer-service'])->deleteJson(self::PATH)->assertStatus(403);
        // 口令对但调用方不是 installer
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => 'utok', 'X-Service-Name' => 'ai-service'])->deleteJson(self::PATH)->assertStatus(403);
        config(['jdy2.installer_undo_token' => '']);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => '', 'X-Service-Name' => 'installer-service'])->deleteJson(self::PATH)->assertStatus(403);
    }

    public function test_requires_company(): void
    {
        config(['jdy2.installer_undo_token' => 'utok']);
        $this->flushHeaders()->withHeaders(self::OK)->deleteJson(self::PATH)->assertStatus(422);
        $this->flushHeaders()->withHeaders(self::OK + ['X-Company-Id' => '1'])->deleteJson('/api/v1/internal/jdy2/form-publish/x/2')->assertStatus(404);
    }
}

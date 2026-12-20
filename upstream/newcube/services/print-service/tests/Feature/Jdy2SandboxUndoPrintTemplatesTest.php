<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（委托第二批 W1；XB2 改）：按原 id 恢复打印模板内部口的口令闸与入参。
 * XB2（RB2 P1-2）：只认 installer 专用口令 X-Installer-Undo-Token + X-Service-Name=installer-service，公共口令不再放行。
 * 恢复本身在真实服务 + 临时库上验证：installer-service/tests/RealEnv/run.sh。
 */
class Jdy2SandboxUndoPrintTemplatesTest extends TestCase
{
    private const PATH = '/api/v1/internal/jdy2/print-templates/7/restore';

    private const OK = ['X-Installer-Undo-Token' => 'utok', 'X-Service-Name' => 'installer-service'];

    public function test_rejects_without_or_with_wrong_token(): void
    {
        config(['jdy2_print.installer_undo_token' => 'utok', 'jdy2_print.internal_token' => 'itok']);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1'])->postJson(self::PATH, ['system_id' => 1])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => 'nope', 'X-Service-Name' => 'installer-service'])->postJson(self::PATH, ['system_id' => 1])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Internal-Service-Token' => 'itok', 'X-Service-Name' => 'installer-service'])->postJson(self::PATH, ['system_id' => 1])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => 'utok', 'X-Service-Name' => 'docgen-service'])->postJson(self::PATH, ['system_id' => 1])->assertStatus(403);
        config(['jdy2_print.installer_undo_token' => '']);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => '', 'X-Service-Name' => 'installer-service'])->postJson(self::PATH, ['system_id' => 1])->assertStatus(403);
    }

    public function test_requires_company_and_system(): void
    {
        config(['jdy2_print.installer_undo_token' => 'utok']);
        $this->flushHeaders()->withHeaders(self::OK)->postJson(self::PATH, ['system_id' => 1])->assertStatus(422);
        $this->flushHeaders()->withHeaders(self::OK + ['X-Company-Id' => '1'])->postJson(self::PATH, [])->assertStatus(422);
    }
}

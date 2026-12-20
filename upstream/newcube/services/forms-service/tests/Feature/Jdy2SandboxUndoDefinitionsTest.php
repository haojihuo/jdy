<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（委托第二批 W1；XB2 改）：删定义内部口的口令闸与入参。
 * XB2（RB2 P1-2）：只认 installer 专用口令 X-Installer-Undo-Token + X-Service-Name=installer-service，公共口令不再放行；
 * 只能删这一栏目的最新一版（DEFINITION_NOT_LATEST，真实库上验证）。
 * 删除本身（MySQL 索引行 + Mongo 正文、被数据引用时 409）在真实服务 + 临时库上验证：installer-service/tests/RealEnv/run.sh。
 */
class Jdy2SandboxUndoDefinitionsTest extends TestCase
{
    private const PATH = '/api/v1/internal/jdy2/form-definitions/12';

    private const OK = ['X-Installer-Undo-Token' => 'utok', 'X-Service-Name' => 'installer-service'];

    public function test_rejects_without_or_with_wrong_token(): void
    {
        config(['jdy2_delegation.installer_undo_token' => 'utok', 'jdy2_audit.internal_token' => 'itok', 'jdy2_audit.internal_token_enforce' => false]);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1'])->deleteJson(self::PATH, ['system_id' => 1, 'column_id' => 2])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => 'nope', 'X-Service-Name' => 'installer-service'])->deleteJson(self::PATH, ['system_id' => 1, 'column_id' => 2])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Internal-Service-Token' => 'itok', 'X-Service-Name' => 'installer-service'])->deleteJson(self::PATH, ['system_id' => 1, 'column_id' => 2])->assertStatus(403);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => 'utok'])->deleteJson(self::PATH, ['system_id' => 1, 'column_id' => 2])->assertStatus(403);
    }

    public function test_closed_when_token_not_configured(): void
    {
        config(['jdy2_delegation.installer_undo_token' => '', 'jdy2_audit.internal_token_enforce' => false]);
        $this->flushHeaders()->withHeaders(['X-Company-Id' => '1', 'X-Installer-Undo-Token' => '', 'X-Service-Name' => 'installer-service'])->deleteJson(self::PATH, ['system_id' => 1, 'column_id' => 2])->assertStatus(403);
    }

    public function test_requires_company_system_and_column(): void
    {
        config(['jdy2_delegation.installer_undo_token' => 'utok', 'jdy2_audit.internal_token_enforce' => false]);
        $this->flushHeaders()->withHeaders(self::OK)->deleteJson(self::PATH, ['system_id' => 1, 'column_id' => 2])->assertStatus(422);
        $this->flushHeaders()->withHeaders(self::OK + ['X-Company-Id' => '1'])->deleteJson(self::PATH, ['system_id' => 1])->assertStatus(422);
        $this->flushHeaders()->withHeaders(self::OK + ['X-Company-Id' => '1'])->deleteJson('/api/v1/internal/jdy2/form-definitions/abc', ['system_id' => 1, 'column_id' => 2])->assertStatus(404);
    }
}

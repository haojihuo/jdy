<?php

namespace Tests\Feature;

use Tests\TestCase;

/** XL：导入导出接口只认网关。直连端口、自带「能新增」权限头，也建不了导入任务。 */
class Jdy2IoGatewayOnlyTest extends TestCase
{
    private const BODY = ['definition_id' => 1, 'system_id' => 1, 'column_id' => 10, 'file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'create'];

    private function forged(array $extra = []): array
    {
        return $extra + ['X-Company-Id' => '11', 'X-User-Id' => '104', 'X-Form-Access-Enforce' => '1', 'X-Form-Can-Create' => '1',
            'X-Form-Can-Read' => '1', 'X-Form-Can-Mutate' => '1', 'X-Form-Data-Scope' => 'all', 'X-Jdy2-Io-Admin' => '1'];
    }

    public function test_direct_calls_without_the_token_are_refused(): void
    {
        config(['jdy2_audit.internal_token' => 'tok', 'jdy2_audit.internal_token_enforce' => false]);
        foreach (['import/start', 'import/preview', 'import/commit', 'import/finish', 'export'] as $p) {
            $this->withHeaders($this->forged())->postJson('/api/v1/forms/instances/'.$p, self::BODY)->assertStatus(401);
            $this->withHeaders($this->forged(['X-Internal-Service-Token' => 'wrong']))->postJson('/api/v1/forms/instances/'.$p, self::BODY)->assertStatus(401);
        }
        $this->withHeaders($this->forged())->getJson('/api/v1/forms/instances/io-settings?definition_id=1&system_id=1&column_id=10')->assertStatus(401);
        $this->withHeaders($this->forged())->putJson('/api/v1/forms/instances/io-settings', ['export_scope' => 'all'])->assertStatus(401);
        $this->withHeaders($this->forged())->getJson('/api/v1/forms/instances/io-jobs')->assertStatus(401);
    }

    public function test_no_token_configured_means_nobody_gets_in(): void
    {
        config(['jdy2_audit.internal_token' => '']);
        $this->withHeaders($this->forged(['X-Internal-Service-Token' => '']))->postJson('/api/v1/forms/instances/import/start', self::BODY)->assertStatus(401);
    }

    public function test_the_gateway_gets_past_the_door(): void
    {
        config(['jdy2_audit.internal_token' => 'tok', 'jdy2_forms_io.import_enabled' => false]);
        // 过了这道门以后由导入本身回答（这里关掉导入，回 404 FORM_IMPORT_DISABLED，说明没被口令挡）
        $this->withHeaders($this->forged(['X-Internal-Service-Token' => 'tok']))->postJson('/api/v1/forms/instances/import/start', self::BODY)
            ->assertStatus(404)->assertJsonPath('code', 'FORM_IMPORT_DISABLED');
    }
}

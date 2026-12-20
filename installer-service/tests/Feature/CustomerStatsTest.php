<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W3 客户统计（installer 侧）：口令、参数校验、空库 0、安装实例 / 近 90 天任务 / 残留计数、清单、不泄露正文。
 */
class CustomerStatsTest extends TestCase
{
    private const URL = '/api/v1/internal/installer/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'Asia/Shanghai'));
        config(['customer_stats.token' => 'cs-stats-token']);
    }

    /** X3 / E4：只认独立统计口令 */
    private function stats(): array
    {
        return ['X-Customer-Stats-Token' => 'cs-stats-token'];
    }

    private function seedData(): void
    {
        $now = now();
        foreach ([['ACTIVE', 'COPY', false, false], ['PARTIAL', 'MANAGED', false, false], ['UNINSTALLED', 'COPY', true, false], ['ACTIVE', 'COPY', false, true]] as $i => [$st, $mode, $sbx, $demo]) {
            DB::table('ins_installations')->insert(['company_id' => 31, 'product_code' => 'com.p.app'.$i, 'version' => '1.0.0', 'target_kind' => 'new_system', 'system_id' => 10 + $i,
                'mode' => $mode, 'status' => $st, 'sandbox' => $sbx, 'demo' => $demo, 'readonly' => $demo, 'bindings_json' => '{"x":"SECRET-BIND"}',
                'field_map_json' => 'SECRET-FIELDMAP', 'journal_json' => 'SECRET-JOURNAL', 'created_at' => $now, 'updated_at' => $now]);
        }
        $tasks = [['SUCCEEDED', $now], ['FAILED', $now], ['COMPENSATED', now()->subDays(10)], ['RUNNING', $now], ['FAILED', now()->subDays(120)]];
        foreach ($tasks as $i => [$st, $at]) {
            DB::table('installer_tasks')->insert(['kind' => 'market_install', 'status' => $st, 'idempotency_key' => 'k'.$i, 'company_id' => 31,
                'payload' => '{"secret":"SECRET-PAYLOAD"}', 'error' => 'SECRET-ERROR', 'created_at' => $at, 'updated_at' => $at]);
        }
        DB::table('ins_residuals')->insert([
            ['installation_id' => 1, 'task_id' => 1, 'company_id' => 31, 'label' => 'form:12', 'message' => 'SECRET-MSG', 'entry_json' => 'SECRET-ENTRY', 'status' => 'OPEN', 'created_at' => $now, 'updated_at' => $now],
            ['installation_id' => 1, 'task_id' => 1, 'company_id' => 31, 'label' => 'form:13', 'message' => null, 'entry_json' => null, 'status' => 'RESOLVED', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function test_internal_token_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory')->assertStatus(403);
        // X3 / E4：installer 原有内部口令即使正确也不再放行
        $this->getJson(self::URL.'?company_ids=1', $this->token())->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', $this->stats())->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', $this->stats())->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $h = $this->stats();
        $this->getJson(self::URL, $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=x', $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), $h)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), $h)->assertOk()->assertJsonCount(200, 'data.companies');
        $this->getJson(self::URL.'/x/inventory', $h)->assertStatus(404);
    }

    public function test_empty_database_gives_zeros(): void
    {
        $r = $this->getJson(self::URL.'?company_ids=5', $this->stats())->assertOk()->assertJsonPath('data.service', 'installer')->assertJsonPath('data.schema_version', 1);
        $item = $r->json('data.companies.5');
        foreach (['installations', 'installations_active', 'tasks_failed_90d', 'residuals', 'tasks_90d'] as $k) {
            $this->assertSame(0, $item[$k], $k);
        }
        $this->assertNull($item['last_task_at']);
        $this->assertSame([], $r->json('data.errors'));
    }

    public function test_batch_counts(): void
    {
        $this->seedData();
        $r = $this->getJson(self::URL.'?company_ids=31,32', $this->stats())->assertOk();
        $a = $r->json('data.companies.31');
        $b = $r->json('data.companies.32');
        $this->assertSame(4, $a['installations']);
        $this->assertSame(3, $a['installations_active']);
        $this->assertSame(1, $a['installations_sandbox']);
        $this->assertSame(1, $a['installations_demo']);
        $this->assertSame(1, $a['installations_readonly']);
        $this->assertEquals(['COPY' => 3, 'MANAGED' => 1], $a['installations_by_mode']);
        $this->assertSame(4, $a['tasks_90d']);
        $this->assertSame(2, $a['tasks_failed_90d']);
        $this->assertSame(1, $a['tasks_running']);
        $this->assertSame('2026-12-14T10:00:00+08:00', $a['last_task_at']);
        $this->assertSame(2, $a['residuals_total']);
        $this->assertSame(1, $a['residuals']);
        $this->assertSame(0, $b['installations']);
        $this->assertNoSecrets($r->getContent());
    }

    public function test_inventory_without_bodies(): void
    {
        $this->seedData();
        $r = $this->getJson(self::URL.'/31/inventory', $this->stats())->assertOk()->assertJsonPath('data.company_id', 31)
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.installations', 4);
        $this->assertCount(4, $r->json('data.installations'));
        $this->assertTrue($r->json('data.installations.0.demo'));
        $this->assertCount(5, $r->json('data.tasks'));
        $this->assertSame('market_install', $r->json('data.tasks.0.type'));
        $this->assertCount(1, $r->json('data.residuals'), '只列未处理');
        $this->assertNoSecrets($r->getContent());
        $this->getJson(self::URL.'/77/inventory', $this->stats())->assertOk()->assertJsonPath('data.installations', []);
    }

    private function assertNoSecrets(string $json): void
    {
        foreach (['SECRET-', 'payload', 'journal', 'bindings_json', 'field_map', 'entry_json', '"message":"SECRET', '"error"'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
    }
}

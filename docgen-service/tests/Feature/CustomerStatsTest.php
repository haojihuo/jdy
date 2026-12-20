<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** W3 客户统计（product/22 W3）：docgen-service 的 internal/docgen/customer-stats 两个只读口 */
class CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Customer-Stats-Token' => 'cs-stats-token'];

    private const URL = '/api/v1/internal/docgen/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_stats.token' => 'cs-stats-token', 'docgen.internal_token' => 'dg-token']);
    }

    private function rule(int $cid, string $status, bool $deleted = false): int
    {
        $now = Carbon::now();

        return DB::table('dg_rules')->insertGetId(['company_id' => $cid, 'name' => '采购转入库', 'status' => $status,
            'source_system_id' => 1, 'source_column_id' => 2, 'source_definition_id' => 3, 'target_system_id' => 1, 'target_column_id' => 4, 'target_definition_id' => 5,
            'split_mode' => 'record', 'config' => json_encode(['mapping' => ['机密字段' => 'x']]), 'created_by' => 1, 'updated_by' => 1,
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $deleted ? $now : null]);
    }

    private function job(int $cid, int $ruleId, string $status, Carbon $at, string $token): void
    {
        DB::table('dg_jobs')->insert(['company_id' => $cid, 'rule_id' => $ruleId, 'rule_version' => 1, 'rule_snapshot' => json_encode(['机密' => 1]),
            'trigger_type' => 'manual', 'triggered_by' => 1, 'run_token' => $token, 'status' => $status, 'error' => '机密错误', 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_token_is_always_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory')->assertStatus(403);
        // X3 / E4：本服务原有的内部口令（网关会自动附带）即使正确也不再放行
        $this->getJson(self::URL.'?company_ids=1', ['X-Docgen-Internal-Token' => 'dg-token'])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Docgen-Internal-Token' => 'dg-token', 'X-Customer-Stats-Token' => 'nope'])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', self::H)->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::URL, self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=1.5', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), self::H)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), self::H)->assertOk()->assertJsonCount(200, 'data.companies');
    }

    public function test_empty_and_counts(): void
    {
        $this->getJson(self::URL.'?company_ids=3', self::H)->assertOk()->assertJsonPath('data.service', 'docgen')
            ->assertJsonPath('data.companies.3.rules', 0)->assertJsonPath('data.companies.3.jobs_30d', 0)->assertJsonPath('data.companies.3.last_job_at', null);

        $a = $this->rule(3, 'enabled');
        $this->rule(3, 'draft');
        $this->rule(3, 'enabled', true);
        $b = $this->rule(4, 'enabled');
        $this->job(3, $a, 'done', Carbon::now(), 't1');
        $this->job(3, $a, 'failed', Carbon::now(), 't2');
        $this->job(3, $a, 'failed', Carbon::now()->subDays(40), 't3');
        $this->job(4, $b, 'partial', Carbon::now(), 't1');
        DB::table('dg_links')->insert(['company_id' => 3, 'link_key' => 'k1', 'rule_id' => $a, 'job_id' => 1, 'item_id' => 1, 'src_system_id' => 1, 'src_column_id' => 2,
            'src_record_id' => 'r1', 'dst_system_id' => 1, 'dst_column_id' => 4, 'dst_definition_id' => 5, 'dst_record_id' => 'd1', 'created_by' => 1,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        $r = $this->getJson(self::URL.'?company_ids=3,4', self::H)->assertOk();
        $i = $r->json('data.companies.3');
        $this->assertSame(2, $i['rules'], '软删的不算');
        $this->assertSame(1, $i['rules_enabled']);
        $this->assertSame(2, $i['jobs_30d']);
        $this->assertSame(1, $i['jobs_failed_30d']);
        $this->assertSame(1, $i['links_active']);
        $this->assertSame(0, $i['writebacks']);
        $this->assertNotNull($i['last_job_at']);
        $this->assertSame(1, $r->json('data.companies.4.jobs_partial_30d'));
    }

    public function test_inventory_has_no_rule_content(): void
    {
        $a = $this->rule(3, 'enabled');
        $other = $this->rule(4, 'enabled');
        $this->job(3, $a, 'failed', Carbon::now(), 't1');
        $this->job(4, $other, 'failed', Carbon::now(), 't1');
        $r = $this->getJson(self::URL.'/3/inventory', self::H)->assertOk()
            ->assertJsonCount(1, 'data.rules')->assertJsonPath('data.rules.0.name', '采购转入库')
            ->assertJsonPath('data.rules.0.jobs', 1)->assertJsonPath('data.rules.0.jobs_failed_30d', 1)
            ->assertJsonPath('data.rules.0.auto', false)->assertJsonPath('data.rules_truncated', false)
            ->assertJsonPath('data.rules.0.enabled', true)->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.jobs_failed_30d', 1);
        $this->assertStringNotContainsString('机密', $r->getContent());
    }
}

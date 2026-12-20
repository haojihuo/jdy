<?php

namespace Tests\Modules\CustomerStats;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W3 客户统计（partner 侧）：口令、参数校验、空库 0、批量计数（归属 / 活跃 / 投诉 / 委托 / 沙箱）、清单、平台摘要、不泄露正文。
 */
class CustomerStatsTest extends TestCase
{
    private const URL = '/api/v1/internal/partner/customer-stats';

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
        $sid = DB::table('pt_subjects')->insertGetId(['subject_type' => 'ENTERPRISE', 'company_id' => 500, 'display_name' => '伙伴甲', 'status' => 'NORMAL', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('pr_bindings')->insert(['company_id' => 11, 'subject_id' => $sid, 'status' => 'ACTIVE', 'source' => 'notify', 'bound_at' => '2026-12-01 10:00:00',
            'effective_at' => '2026-12-05 10:00:00', 'effective_basis' => 'active', 'reg_ip_hash' => str_repeat('a', 64), 'mobile_prefix' => '1380013',
            'changed_reason' => 'SECRET-REASON', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('pr_binding_changes')->insert(['company_id' => 11, 'action' => 'REBIND', 'from_subject_id' => 1, 'to_subject_id' => $sid, 'reason' => 'SECRET-REASON',
            'source' => 'platform', 'status' => 'EXECUTED', 'created_at' => $now, 'updated_at' => $now]);
        // 活跃：今天 2 人、5 天前 1 人（另一人）、20 天前 1 人、40 天前 1 人（不计入 30 天）
        foreach ([[1, '2026-12-14'], [2, '2026-12-14'], [3, '2026-12-09'], [1, '2026-11-24'], [4, '2026-11-01']] as [$u, $d]) {
            DB::table('pt_activity_days')->insert(['company_id' => 11, 'user_id' => $u, 'day' => $d, 'created_at' => $now]);
        }
        DB::table('pt_activity_days')->insert(['company_id' => 12, 'user_id' => 9, 'day' => '2026-12-13', 'created_at' => $now]);
        foreach ([['C1', 'SUBMITTED', 'SEVERE'], ['C2', 'DEFENDING', 'GENERAL'], ['C3', 'CLOSED', 'MINOR']] as [$no, $st, $sev]) {
            DB::table('ps_complaints')->insert(['complaint_no' => $no, 'subject_id' => $sid, 'client_company_id' => 11, 'complainant_user_id' => 77, 'relation_type' => 'COOP',
                'type' => 'QUALITY', 'severity' => $sev, 'content' => 'SECRET-CONTENT', 'evidence' => 'SECRET-EVIDENCE', 'status' => $st, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ([['WT1', 'IN_PROGRESS'], ['WT2', 'COMPLETED']] as $i => [$no, $st]) {
            $dlg = DB::table('dlg_delegations')->insertGetId(['no' => $no, 'customer_company_id' => 11, 'customer_name' => '客户', 'partner_subject_id' => $sid, 'partner_name' => '伙伴甲',
                'types' => json_encode(['build_new']), 'scope_json' => json_encode(['secret' => 'SECRET-SCOPE']), 'status' => $st, 'requirement_md' => 'SECRET-REQ',
                'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('sbx_sandboxes')->insert(['delegation_id' => $dlg, 'customer_company_id' => 11, 'sandbox_company_id' => 900 + $i, 'system_ids' => '[]',
                'state' => $i === 0 ? 'READY' : 'DESTROYED', 'error' => 'SECRET-ERR', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function test_internal_token_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', ['X-Partner-Internal-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory', ['X-Partner-Internal-Token' => 'bad'])->assertStatus(403);
        // X3 / E4：本服务原有内部口令即使正确也不再放行
        $this->getJson(self::URL.'?company_ids=1', $this->internal())->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', $this->stats())->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', $this->stats())->assertStatus(403);
        // 平台摘要走网关口令 + 平台管理员
        $this->getJson('/api/v1/partner/admin/customers/1/partner-summary', $this->gw(5))->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $h = $this->stats();
        $this->getJson(self::URL, $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=1,abc', $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=0', $h)->assertStatus(422);
        $this->getJson(self::URL.'?company_ids=-3', $h)->assertStatus(422);
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), $h)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), $h)->assertOk()->assertJsonCount(200, 'data.companies');
        // 数组写法 + 去重
        $r = $this->getJson(self::URL.'?company_ids[]=3&company_ids[]=1&company_ids[]=3', $h)->assertOk();
        $this->assertSame(['3', '1'], array_map('strval', array_keys($r->json('data.companies'))));
        // 非法 cid → 404
        $this->getJson(self::URL.'/abc/inventory', $h)->assertStatus(404);
    }

    public function test_empty_database_gives_zeros(): void
    {
        $r = $this->getJson(self::URL.'?company_ids=7', $this->stats())->assertOk()
            ->assertJsonPath('code', 'OK')->assertJsonPath('data.service', 'partner')->assertJsonPath('data.schema_version', 1);
        $this->assertStringContainsString('"companies":{"7":{', $r->getContent());
        $this->assertSame([], $r->json('data.errors'));
        $item = $r->json('data.companies.7');
        $this->assertSame('natural', $item['source']);
        $this->assertNull($item['subject_id']);
        $this->assertNull($item['last_active_day']);
        foreach (['active_days_30d', 'active_days_prev_30d', 'dau', 'wau', 'mau', 'complaints_open', 'complaints_open_high', 'delegations_active', 'sandboxes'] as $k) {
            $this->assertSame(0, $item[$k], $k);
        }
    }

    public function test_batch_counts(): void
    {
        $this->seedData();
        DB::table('pt_activity_days')->insert(['company_id' => 11, 'user_id' => 5, 'day' => '2026-12-13', 'created_at' => now()]);
        $r = $this->getJson(self::URL.'?company_ids=11,12', $this->stats())->assertOk();
        $a = $r->json('data.companies.11');
        $b = $r->json('data.companies.12');
        $this->assertSame('partner', $a['source']);
        $this->assertSame('伙伴甲', $a['subject_name']);
        $this->assertSame('2026-12-01T10:00:00+08:00', $a['bound_at']);
        $this->assertSame('ACTIVE', $a['binding_status']);
        $this->assertSame(4, $a['active_days_30d']);       // 12-14、12-13、12-09、11-24
        $this->assertSame(1, $a['active_days_prev_30d']);  // 11-01
        $this->assertSame(1, $a['dau']);                   // 昨天 12-13
        $this->assertSame(2, $a['dau_today']);
        $this->assertSame(4, $a['wau']);                   // 1、2、3（12-09）、5
        $this->assertSame(4, $a['mau']);
        $this->assertSame('2026-12-14', $a['last_active_day']);
        $this->assertSame(2, $a['complaints_open']);
        $this->assertSame(1, $a['complaints_open_high']);
        $this->assertSame(3, $a['complaints_total']);
        $this->assertSame(1, $a['delegations_active']);
        $this->assertEquals(['IN_PROGRESS' => 1, 'COMPLETED' => 1], $a['delegations_by_status']);
        $this->assertSame(2, $a['sandboxes']);
        $this->assertSame(1, $a['sandboxes_active']);
        $this->assertSame('natural', $b['source']);
        $this->assertSame(1, $b['mau']);
        $this->assertSame(1, $b['dau']);
        // 孤儿绑定不算 partner
        DB::table('pr_bindings')->where('company_id', 11)->update(['status' => 'ORPHAN']);
        $c = $this->getJson(self::URL.'?company_ids=11', $this->stats())->json('data.companies.11');
        $this->assertSame('natural', $c['source']);
        $this->assertNull($c['subject_id']);
        $this->assertSame('ORPHAN', $c['binding_status']);
        $this->assertNoSecrets($r->getContent());
    }

    public function test_inventory_and_summary_without_bodies(): void
    {
        $this->seedData();
        $r = $this->getJson(self::URL.'/11/inventory', $this->stats())->assertOk()->assertJsonPath('data.company_id', 11)
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.complaints_open', 2);
        $this->assertSame('伙伴甲', $r->json('data.binding.subject_name'));
        $this->assertSame('notify', $r->json('data.binding.source'));
        $this->assertCount(1, $r->json('data.binding_changes'));
        $this->assertSame('REBIND', $r->json('data.binding_changes.0.action'));
        $this->assertCount(2, $r->json('data.delegations'));
        $this->assertSame(['build_new'], $r->json('data.delegations.1.scope'));
        $this->assertCount(2, $r->json('data.sandboxes'));
        $this->assertCount(3, $r->json('data.complaints'));
        $trend = $r->json('data.active_trend_30d');
        $this->assertCount(30, $trend);
        $this->assertSame(['day' => '2026-11-15', 'users' => 0], $trend[0]);
        $this->assertSame(['day' => '2026-12-14', 'users' => 2], $trend[29]);
        $this->assertSame(['day' => '2026-11-24', 'users' => 1], $trend[9]);
        $this->assertNoSecrets($r->getContent());

        // 列表超过 50 条截断
        for ($i = 0; $i < 55; $i++) {
            DB::table('pr_binding_changes')->insert(['company_id' => 11, 'action' => 'REBIND', 'reason' => 'x', 'source' => 'platform', 'status' => 'REJECTED', 'created_at' => now(), 'updated_at' => now()]);
        }
        $t = $this->getJson(self::URL.'/11/inventory', $this->stats())->assertJsonPath('data.truncated', true);
        $this->assertCount(50, $t->json('data.binding_changes'));

        // 没有任何数据的企业：清单为空、不报错
        $this->getJson(self::URL.'/99/inventory', $this->stats())->assertOk()->assertJsonPath('data.binding', null)->assertJsonPath('data.delegations', []);

        $s = $this->getJson('/api/v1/partner/admin/customers/11/partner-summary', $this->admin())->assertOk();
        $this->assertSame(2, $s->json('data.summary.complaints_open'));
        $this->assertCount(2, $s->json('data.delegations'));
        $this->assertNoSecrets($s->getContent());
    }

    private function assertNoSecrets(string $json): void
    {
        foreach (['SECRET-', 'reg_ip_hash', 'mobile_prefix', '1380013', 'requirement_md', 'scope_json', 'content', 'evidence', 'complainant_user_id', 'customer_name'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
    }
}

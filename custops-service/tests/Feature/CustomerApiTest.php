<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSources;
use Tests\TestCase;

/** C1 对网关 API（C0 §4）：鉴权、列表筛选排序、统计卡、概况、页签降级、定义查看、标签、刷新、审计 */
class CustomerApiTest extends TestCase
{
    private FakeSources $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
    }

    private const BASE = '/api/v1/platform/customer-center';

    public function test_gateway_token_and_platform_admin_required(): void
    {
        $this->getJson(self::BASE.'/customers')->assertStatus(403)->assertJsonPath('code', 'CUSTOPS_FORBIDDEN');
        $this->getJson(self::BASE.'/customers', $this->gw(900, true, 'wrong'))->assertStatus(403)->assertJsonPath('code', 'CUSTOPS_FORBIDDEN');
        $this->getJson(self::BASE.'/customers', $this->gw(900, false))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $h = $this->gw();
        $h['X-User-Id'] = '0';
        $this->getJson(self::BASE.'/customers', $h)->assertStatus(401);
        config(['custops.gateway_token' => '']);
        $this->getJson(self::BASE.'/customers', $this->gw(900, true, ''))->assertStatus(403);
    }

    public function test_list_default_hides_platform_and_bridge_and_presents_row(): void
    {
        $r = $this->getJson(self::BASE.'/customers', $this->gw())->assertOk();
        $this->assertSame(2, $r->json('data.total'));
        $ids = array_column($r->json('data.items'), 'company_id');
        $this->assertSame([13, 12], $ids);   // 默认按注册时间倒序
        $row = collect($r->json('data.items'))->firstWhere('company_id', 12);
        foreach (['company_id', 'name', 'edition_code', 'sub_status', 'days_left', 'wallet_balance_cents', 'members_total', 'activity',
            'health_score', 'health_color', 'risk', 'risk_reasons', 'tags', 'data_gaps', 'snapshot_at', 'hidden_kind', 'storage_mb'] as $k) {
            $this->assertArrayHasKey($k, $row, $k);
        }
        $this->assertSame(20, $row['days_left']);
        $this->assertStringEndsWith('+08:00', $row['expires_at']);
        $this->assertArrayNotHasKey('raw', $row);
        $this->assertNotNull($r->json('data.snapshot_date'));

        $all = $this->getJson(self::BASE.'/customers?include_hidden=1', $this->gw())->assertOk();
        $this->assertSame(4, $all->json('data.total'));
    }

    public function test_list_filters_and_sort(): void
    {
        $g = $this->gw();
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?keyword=杭州', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?keyword=12', $g)->json('data.items'), 'company_id'));
        $this->assertSame([13], array_column($this->getJson(self::BASE.'/customers?sub_status=trial', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?edition=PRO,BASIC', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?expire_within=30', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?source=partner&subject_id=77', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?has_apps=1', $g)->json('data.items'), 'company_id'));
        $this->assertSame([13], array_column($this->getJson(self::BASE.'/customers?has_open_complaints=1', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?wallet_min=1000', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?region='.urlencode('浙江省 杭州市'), $g)->json('data.items'), 'company_id'));
        $this->assertSame([12, 13], array_column($this->getJson(self::BASE.'/customers?sort=days_left&order=asc', $g)->json('data.items'), 'company_id'));
        $this->assertSame([12, 13], array_column($this->getJson(self::BASE.'/customers?sort=records_total&order=desc', $g)->json('data.items'), 'company_id'));
        $p = $this->getJson(self::BASE.'/customers?page=2&page_size=1', $g)->assertOk();
        $this->assertSame([12], array_column($p->json('data.items'), 'company_id'));
        $this->assertSame(2, $p->json('data.total'));

        $this->getJson(self::BASE.'/customers?sort=raw', $g)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::BASE.'/customers?sub_status=bogus', $g)->assertStatus(422);
        $this->getJson(self::BASE.'/customers?page_size=101', $g)->assertStatus(422);
        $this->getJson(self::BASE.'/customers?tag_id=1;drop', $g)->assertStatus(422);
        // 关键词里的通配符按字面量
        $this->assertSame(0, $this->getJson(self::BASE.'/customers?keyword=%25', $g)->json('data.total'));
    }

    public function test_stats_and_filters(): void
    {
        $s = $this->getJson(self::BASE.'/stats', $this->gw())->assertOk();
        $this->assertSame(2, $s->json('data.total'));
        $this->assertSame(1, $s->json('data.paid'));
        $this->assertSame(1, $s->json('data.trial'));
        $this->assertSame(1, $s->json('data.expiring_30d'));
        $f = $this->getJson(self::BASE.'/filters', $this->gw())->assertOk();
        $this->assertContains(['id' => 77, 'name' => '杭州服务商'], $f->json('data.subjects'));
    }

    public function test_overview_sections_and_partial(): void
    {
        $this->f->down['partner'] = 'timeout';
        $r = $this->getJson(self::BASE.'/customers/12/overview', $this->gw())->assertOk();
        $this->assertSame('overview', $r->json('data.tab'));
        $this->assertTrue($r->json('data.partial'));
        $this->assertSame('ok', $r->json('data.sections.snapshot.status'));
        $this->assertSame('ok', $r->json('data.sections.company.status'));
        $this->assertSame('杭州甲公司', $r->json('data.sections.company.data.name'));
        $this->assertSame('ok', $r->json('data.sections.billing.status'));
        $this->assertSame('PRO', $r->json('data.sections.billing.data.edition_code'));
        $this->assertSame('timeout', $r->json('data.sections.activity.status'));
        $this->assertSame('暂不可用', $r->json('data.sections.activity.message'));

        $a = DB::table('cs_audit_outbox')->where('action', 'customer.detail.view')->orderByDesc('id')->first();
        $this->assertSame(12, (int) $a->company_id);
        $this->assertSame(900, (int) $a->actor_user_id);
        $this->assertSame('req-test-0001', $a->request_id);
    }

    public function test_overview_without_snapshot_collects_live_and_404_for_unknown(): void
    {
        DB::table('cs_customer_snapshot')->where('company_id', 13)->delete();
        $this->getJson(self::BASE.'/customers/13/overview', $this->gw())->assertOk()->assertJsonPath('data.sections.snapshot.data.name', '宁波乙公司');
        $this->assertTrue(DB::table('cs_customer_snapshot')->where('company_id', 13)->exists());
        $this->getJson(self::BASE.'/customers/999/overview', $this->gw())->assertStatus(404)->assertJsonPath('code', 'CUSTOMER_NOT_FOUND');
        $this->getJson(self::BASE.'/customers/999/tabs/build', $this->gw())->assertStatus(404);
    }

    public function test_build_tab_fans_out_and_degrades_per_section(): void
    {
        $this->f->down['print'] = 500;
        $r = $this->getJson(self::BASE.'/customers/12/tabs/build', $this->gw())->assertOk();
        $this->assertTrue($r->json('data.partial'));
        $this->assertSame('ok', $r->json('data.sections.company.status'));
        $this->assertSame('采购系统', $r->json('data.sections.company.data.systems.0.name'));
        $this->assertSame(120, $r->json('data.sections.forms.data.columns.45.records'));
        $this->assertSame('error', $r->json('data.sections.print.status'));
        $this->assertSame('ok', $r->json('data.sections.survey.status'));
        foreach (['company', 'forms', 'workflow', 'print', 'datafactory', 'page', 'ai', 'survey', 'docgen'] as $k) {
            $this->assertArrayHasKey($k, $r->json('data.sections'));
        }
    }

    public function test_storage_tab_has_not_configured_and_trend(): void
    {
        $r = $this->getJson(self::BASE.'/customers/12/tabs/storage', $this->gw())->assertOk();
        $this->assertSame('not_configured', $r->json('data.sections.weboffice.status'));
        $this->assertSame('未接入', $r->json('data.sections.weboffice.message'));
        $this->assertSame(300.5, $r->json('data.sections.oss.data.storage_mb'));
        $this->assertSame('ok', $r->json('data.sections.trend.status'));
        $this->assertCount(1, $r->json('data.sections.trend.data'));
    }

    public function test_members_tab_masks_personal_fields(): void
    {
        $r = $this->getJson(self::BASE.'/customers/12/tabs/members', $this->gw())->assertOk();
        $m = $r->json('data.sections.users.data.members.0');
        $this->assertSame(501, $m['user_id']);
        $this->assertArrayNotHasKey('mobile', $m);
        $this->assertStringNotContainsString('13812345678', $r->getContent());
    }

    public function test_other_tabs_and_unknown_tab(): void
    {
        foreach (['billing', 'usage', 'apps', 'ai', 'partner', 'tickets', 'followup', 'logs'] as $tab) {
            $r = $this->getJson(self::BASE.'/customers/12/tabs/'.$tab, $this->gw())->assertOk();
            $this->assertSame($tab, $r->json('data.tab'));
        }
        $this->getJson(self::BASE.'/customers/12/tabs/secrets', $this->gw())->assertStatus(404)->assertJsonPath('code', 'TAB_UNKNOWN');
        $logs = $this->getJson(self::BASE.'/customers/12/tabs/logs', $this->gw())->assertOk();
        $this->assertNotEmpty($logs->json('data.sections.audit.data.items'));
        $this->assertSame('customer.detail.view', $logs->json('data.sections.audit.data.items.0.action'));
    }

    public function test_definition_view_proxies_sanitizes_and_audits(): void
    {
        $r = $this->getJson(self::BASE.'/customers/12/definitions/forms/form_schema/45', $this->gw())->assertOk();
        $this->assertSame('form_schema', $r->json('data.kind'));
        $this->assertSame('金额', $r->json('data.definition.fields.0.label'));
        $this->assertArrayNotHasKey('api_token', $r->json('data.definition'));
        $this->assertStringNotContainsString('13900001111', $r->getContent());
        $a = DB::table('cs_audit_outbox')->where('action', 'customer.definition.view')->orderByDesc('id')->first();
        $this->assertSame('L1', $a->level);
        $this->assertSame('forms:form_schema:45', $a->target_id);

        $this->getJson(self::BASE.'/customers/12/definitions/forms/form_schema/46', $this->gw())->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson(self::BASE.'/customers/12/definitions/forms/flow/45', $this->gw())->assertStatus(404)->assertJsonPath('code', 'DEFINITION_KIND_UNKNOWN');
        $this->getJson(self::BASE.'/customers/12/definitions/billing/x/1', $this->gw())->assertStatus(404)->assertJsonPath('code', 'DEFINITION_KIND_UNKNOWN');
        $this->getJson(self::BASE.'/customers/12/definitions/forms/form_schema/..%2F..%2Fetc', $this->gw())->assertStatus(404);
        $this->f->down['workflow'] = 503;
        $this->getJson(self::BASE.'/customers/12/definitions/workflow/flow/45', $this->gw())->assertStatus(502)->assertJsonPath('code', 'SOURCE_UNAVAILABLE');
        $this->assertSame(5, DB::table('cs_audit_outbox')->where('action', 'customer.definition.view')->count());
    }

    public function test_tags_crud_filter_and_audit(): void
    {
        $g = $this->gw();
        $t1 = $this->postJson(self::BASE.'/tags', ['name' => '重点客户', 'color' => 'error'], $g)->assertStatus(201)->json('data.id');
        $t2 = $this->postJson(self::BASE.'/tags', ['name' => '续费跟进'], $g)->assertStatus(201)->json('data.id');
        $this->postJson(self::BASE.'/tags', ['name' => '重点客户'], $g)->assertStatus(409)->assertJsonPath('code', 'TAG_EXISTS');
        $this->postJson(self::BASE.'/tags', ['name' => '<b>x</b>'], $g)->assertStatus(422);
        $this->postJson(self::BASE.'/tags', ['name' => str_repeat('长', 21)], $g)->assertStatus(422);

        $this->putJson(self::BASE.'/customers/12/tags', ['tag_ids' => [$t1, $t2]], $g)->assertOk()->assertJsonCount(2, 'data.tags');
        $this->putJson(self::BASE.'/customers/12/tags', ['tag_ids' => [999]], $g)->assertStatus(422);
        $this->putJson(self::BASE.'/customers/999/tags', ['tag_ids' => []], $g)->assertStatus(404);
        $this->assertSame([12], array_column($this->getJson(self::BASE.'/customers?tag_id='.$t1, $g)->json('data.items'), 'company_id'));
        $row = collect($this->getJson(self::BASE.'/customers', $g)->json('data.items'))->firstWhere('company_id', 12);
        $this->assertSame(['重点客户', '续费跟进'], array_column($row['tags'], 'name'));
        $this->assertSame(1, collect($this->getJson(self::BASE.'/tags', $g)->json('data'))->firstWhere('id', $t1)['customers']);

        $this->putJson(self::BASE.'/customers/12/tags', ['tag_ids' => [$t2]], $g)->assertOk();
        $this->deleteJson(self::BASE.'/tags/'.$t2, [], $g)->assertOk()->assertJsonPath('data.customers_untagged', 1);
        $this->deleteJson(self::BASE.'/tags/'.$t2, [], $g)->assertStatus(404);
        $a = DB::table('cs_audit_outbox')->where('action', 'customer.tags.update')->orderBy('id')->get();
        $this->assertCount(2, $a);
        $this->assertEquals(['before' => [$t1, $t2], 'after' => [$t2]], json_decode($a[1]->detail, true));   // MySQL JSON 会重排键序
        $this->assertSame(2, DB::table('cs_audit_outbox')->where('action', 'tag.create')->count());
    }

    public function test_refresh_is_throttled(): void
    {
        $this->f->stats['forms'][12]['records_total'] = 9999;
        $this->postJson(self::BASE.'/customers/12/refresh', [], $this->gw())->assertOk()->assertJsonPath('data.sections.snapshot.data.records_total', 9999);
        $this->postJson(self::BASE.'/customers/12/refresh', [], $this->gw())->assertStatus(429);
        $this->postJson(self::BASE.'/customers/999/refresh', [], $this->gw())->assertStatus(404);
    }

    public function test_sources_status(): void
    {
        $this->f->down['ai'] = 'timeout';
        $this->getJson(self::BASE.'/customers/12/tabs/ai', $this->gw())->assertOk();
        $r = $this->getJson(self::BASE.'/sources', $this->gw())->assertOk();
        $ai = collect($r->json('data.sources'))->firstWhere('service', 'ai');
        $this->assertTrue($ai['configured']);
        $this->assertSame(1, $ai['fail_count']);
        $this->assertFalse(collect($r->json('data.sources'))->firstWhere('service', 'weboffice')['configured']);
        $this->assertSame('done', $r->json('data.last_run.status'));
        $this->assertStringNotContainsString('tok-', $r->getContent());
        $this->assertStringNotContainsString('.test', $r->getContent());
    }

    public function test_list_audit_records_filter_summary_without_long_keyword(): void
    {
        $kw = str_repeat('甲', 30);
        $this->getJson(self::BASE.'/customers?keyword='.urlencode($kw).'&risk=high', $this->gw())->assertOk();
        $a = DB::table('cs_audit_outbox')->where('action', 'customer.list.view')->orderByDesc('id')->first();
        $d = json_decode($a->detail, true);
        $this->assertSame(20, mb_strlen($d['filters']['keyword']));
        $this->assertSame('high', $d['filters']['risk']);
        $this->assertNull($a->company_id);
    }
}

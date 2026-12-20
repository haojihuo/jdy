<?php

namespace Tests\Feature;

use App\Site\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** S5 · 站点管理、下线 / 恢复双审、2FA、代客调整、主题区块库 */
class SiteAdminSitesTest extends TestCase
{
    use RefreshDatabase;
    use SiteAdminSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSiteAdmin();
        Http::preventStrayRequests();
        Http::fake($this->levelStub() + ['log.test/*' => Http::response(['ok' => true])]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSiteAdmin();
        parent::tearDown();
    }

    public function test_non_platform_callers_get_403(): void
    {
        $this->makeSite(5, 'acme-five');
        // 普通企业管理员
        $this->getJson('/api/v1/website-admin/sites', $this->tenantHeaders(5))->assertStatus(403);
        // 自称平台但不是平台企业
        $this->getJson('/api/v1/website-admin/sites', ['X-Platform-Admin' => '1'] + $this->tenantHeaders(5))->assertStatus(403);
        // 没有网关口令
        $h = $this->adminHeaders();
        unset($h['X-Site-Gateway-Token']);
        $this->assertContains($this->getJson('/api/v1/website-admin/sites', $h)->status(), [401, 403]);
        $this->postJson('/api/v1/website-admin/safety/words', ['words' => ['x1']], $this->tenantHeaders(5))->assertStatus(403);
        // 平台员工可以
        $this->getJson('/api/v1/website-admin/sites', $this->adminHeaders())->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_overview_list_filter_and_detail(): void
    {
        $a = $this->makeSite(5, 'acme-five', ['status' => 'published']);
        $this->makeSite(6, 'acme-six', ['offline' => true, 'offline_reason' => '违规']);
        $this->makeSite(7, 'acme-seven', ['review_status' => 'pending']);

        $o = $this->getJson('/api/v1/website-admin/overview', $this->adminHeaders())->assertOk()->json('data');
        $this->assertSame([3, 1, 1, 1], [$o['total'], $o['online'], $o['offline'], $o['pending_review']]);

        $this->getJson('/api/v1/website-admin/sites?status=offline', $this->adminHeaders())->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.slug', 'acme-six')
            ->assertJsonPath('data.items.0.status', 'offline')->assertJsonPath('data.items.0.offline_reason', '违规');
        $this->getJson('/api/v1/website-admin/sites?q=seven', $this->adminHeaders())->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/website-admin/sites?q=5', $this->adminHeaders())->assertOk()->assertJsonPath('data.items.0.company_id', 5);
        // LIKE 通配符被转义
        $this->getJson('/api/v1/website-admin/sites?q=%25', $this->adminHeaders())->assertOk()->assertJsonPath('data.total', 0);

        $d = $this->getJson('/api/v1/website-admin/sites/'.$a->id, $this->adminHeaders())->assertOk()->json('data');
        $this->assertSame('online', $d['site']['status']);
        $this->assertArrayHasKey('versions', $d);
        $this->assertCount(5, $d['content']['kinds']);
        $this->assertNull($d['pending_change']);
        $this->getJson('/api/v1/website-admin/sites/999999', $this->adminHeaders())->assertStatus(404);
    }

    public function test_offline_needs_2fa_and_second_person(): void
    {
        $site = $this->makeSite(5, 'acme-five', ['status' => 'published']);
        $url = '/api/v1/website-admin/sites/'.$site->id.'/status-changes';

        // 没 2FA
        $this->postJson($url, ['action' => 'offline', 'reason' => '涉嫌违规内容'], $this->adminHeaders(10))
            ->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED');
        // 原因太短
        $this->postJson($url, ['action' => 'offline', 'reason' => '短'], $this->verified(10))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');

        $c = $this->postJson($url, ['action' => 'offline', 'reason' => '涉嫌违规内容'], $this->verified(10))->assertStatus(201)->json('data');
        $this->assertSame('pending', $c['status']);
        $this->assertTrue($c['requested_by_me']);
        $this->assertFalse($c['actions']['approve']);
        $this->assertFalse(Site::query()->find($site->id)->offline, '复核前站点照旧');

        // 同一站点只能一张 pending
        $this->postJson($url, ['action' => 'offline', 'reason' => '再提一次试试'], $this->verified(11))->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');

        $base = '/api/v1/website-admin/status-changes/changes/'.$c['id'];
        // 自己不能复核（同 user_id）；同员工号换账号也不行
        $this->postJson($base.'/approve', [], $this->verified(10))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->postJson($base.'/approve', [], $this->verified(12, 1010))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        // 复核也要 2FA
        $this->postJson($base.'/approve', [], $this->adminHeaders(11))->assertStatus(428);
        // 别人不能撤回
        $this->postJson($base.'/withdraw', [], $this->adminHeaders(11))->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        // 拒绝要原因
        $this->postJson($base.'/reject', ['reason' => ''], $this->verified(11))->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');

        $list = $this->getJson('/api/v1/website-admin/status-changes/changes?status=pending', $this->adminHeaders(11))->assertOk()->json('data');
        $this->assertSame(1, $list['pending_count']);
        $this->assertTrue($list['items'][0]['actions']['approve']);

        $done = $this->postJson($base.'/approve', ['note' => '核实'], $this->verified(11))->assertOk()->json('data');
        $this->assertSame('approved', $done['status']);
        $s = Site::query()->find($site->id);
        $this->assertTrue($s->offline);
        $this->assertSame('涉嫌违规内容', $s->offline_reason);
        $this->postJson($base.'/approve', [], $this->verified(12))->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');

        // 恢复：发起 → 撤回（本人）→ 再发起 → 别人通过
        $r = $this->postJson($url, ['action' => 'restore', 'reason' => '已整改完毕'], $this->verified(11))->assertStatus(201)->json('data');
        $this->postJson('/api/v1/website-admin/status-changes/changes/'.$r['id'].'/withdraw', [], $this->adminHeaders(11))->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $r = $this->postJson($url, ['action' => 'restore', 'reason' => '已整改完毕'], $this->verified(11))->assertStatus(201)->json('data');
        $this->postJson('/api/v1/website-admin/status-changes/changes/'.$r['id'].'/approve', [], $this->verified(10))->assertOk();
        $this->assertFalse(Site::query()->find($site->id)->offline);
        // 没下线不能恢复
        $this->postJson($url, ['action' => 'restore', 'reason' => '已整改完毕'], $this->verified(11))->assertStatus(409);
    }

    public function test_stale_change_is_refused(): void
    {
        $site = $this->makeSite(5, 'acme-five', ['status' => 'published']);
        $c = $this->postJson('/api/v1/website-admin/sites/'.$site->id.'/status-changes', ['action' => 'offline', 'reason' => '涉嫌违规内容'], $this->verified(10))->json('data');
        $site->update(['maintenance' => true]); // 提交后状态变了
        $this->postJson('/api/v1/website-admin/status-changes/changes/'.$c['id'].'/approve', [], $this->verified(11))->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->assertSame('pending', DB::table('site_admin_changes')->where('id', $c['id'])->value('status'));
    }

    public function test_2fa_token_is_checked_with_ops_service_fail_closed(): void
    {
        $site = $this->makeSite(5, 'acme-five', ['status' => 'published']);
        $url = '/api/v1/website-admin/sites/'.$site->id.'/status-changes';
        $body = ['action' => 'offline', 'reason' => '涉嫌违规内容'];
        $tok = ['X-Ops-Verify-Token' => 'tok_abcdefghijklmnop1234'];

        // ops-service 没配 → 503
        config(['site_admin.ops_internal_token' => '']);
        $this->postJson($url, $body, $this->adminHeaders(10, $tok))->assertStatus(503)->assertJsonPath('code', 'OPS_2FA_UNAVAILABLE');
        config(['site_admin.ops_internal_token' => 'ops-internal-test']);

        // 无效凭证 → 428；ops 500 → 503；别人的凭证（员工号不一致）→ 428；有效 → 过
        Http::fake(['ops.test/*' => Http::sequence()
            ->push(['data' => ['valid' => false]])
            ->push(['message' => 'boom'], 500)
            ->push(['data' => ['valid' => true, 'staff_id' => 77]])
            ->push(['data' => ['valid' => true, 'staff_id' => 1010]]),
        ]);
        $this->postJson($url, $body, $this->adminHeaders(10, $tok))->assertStatus(428);
        $this->postJson($url, $body, $this->adminHeaders(10, $tok))->assertStatus(503);
        $this->postJson($url, $body, $this->adminHeaders(10, $tok + ['X-Ops-Staff-Id' => '1010']))->assertStatus(428);
        $this->postJson($url, $body, $this->adminHeaders(10, $tok + ['X-Ops-Staff-Id' => '1010']))->assertStatus(201);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'ops.test/api/v1/internal/ops/2fa/check')
            && $r->hasHeader('X-Ops-Internal-Token', 'ops-internal-test') && $r['user_id'] === 10);
        // 格式不对的凭证不外发
        $this->postJson($url, $body, $this->adminHeaders(10, ['X-Ops-Verify-Token' => 'bad token']))->assertStatus(428);
    }

    public function test_assist_requires_customer_grant_and_2fa(): void
    {
        // FD7：代客调整改用 Q3 的官网授权（grantee_type = platform_staff），不再问 custops 的 Y3 只读授权
        $site = $this->makeSite(5, 'acme-five');
        $base = '/api/v1/website-admin/sites/'.$site->id.'/assist';

        // 代建授权功能关着 → unavailable，不能看草稿（fail-closed）
        config(['site_delegate.enabled' => false]);
        $this->getJson($base, $this->adminHeaders())->assertOk()->assertJsonPath('data.grant_source', 'unavailable');
        $this->getJson($base.'/config', $this->verified())->assertStatus(503);
        config(['site_delegate.enabled' => true]);

        // 没授权 → 403；别家企业给平台的授权不算
        $this->makeSite(6, 'acme-six');
        $this->postJson('/api/v1/website/delegate/grants', ['grantee_type' => 'platform_staff', 'days' => 3], $this->tenantHeaders(6))->assertStatus(201);
        $this->getJson($base, $this->adminHeaders())->assertOk()->assertJsonPath('data.grant_source', 'site_delegate')->assertJsonPath('data.active_grant', null);
        $this->getJson($base.'/config', $this->verified())->assertStatus(403)->assertJsonPath('code', 'ASSIST_GRANT_REQUIRED');

        // 客户超管授权平台协助（普通成员不能授）
        $this->postJson('/api/v1/website/delegate/grants', ['grantee_type' => 'platform_staff', 'days' => 3], $this->tenantHeaders(5, 201))->assertStatus(403);
        $g = $this->postJson('/api/v1/website/delegate/grants', ['grantee_type' => 'platform_staff', 'days' => 3, 'note' => '电话里说改公司名'], $this->tenantHeaders(5))
            ->assertStatus(201)->assertJsonPath('data.grant.grantee_type', 'platform_staff')->json('data.grant');
        $this->postJson('/api/v1/website/delegate/grants', ['grantee_type' => 'platform_staff', 'days' => 3], $this->tenantHeaders(5))->assertStatus(409);
        $this->postJson('/api/v1/website/delegate/grants', ['grantee_type' => 'platform_staff', 'days' => 31], $this->tenantHeaders(5))->assertStatus(422);
        $this->postJson('/api/v1/website/delegate/grants', ['grantee_type' => 'nobody'], $this->tenantHeaders(5))->assertStatus(422);
        $this->getJson($base, $this->adminHeaders())->assertOk()->assertJsonPath('data.active_grant.grant_no', $g['grant_no']);

        // 读草稿：平台身份 + 2FA（没 2FA → 428）
        $this->getJson($base.'/config', $this->adminHeaders())->assertStatus(428);
        $cfg = $this->getJson($base.'/config', $this->verified())->assertOk()->json('data');

        $config = $cfg['config'];
        $config['brand']['name'] = '代客改过的名字';
        // 没 2FA
        $this->putJson($base.'/config', ['config' => $config, 'reason' => '客户电话要求改名', 'base_hash' => $cfg['base_hash']], $this->adminHeaders())->assertStatus(428);
        // 基线不对（客户同时在改）
        $this->putJson($base.'/config', ['config' => $config, 'reason' => '客户电话要求改名', 'base_hash' => str_repeat('0', 64)], $this->verified())->assertStatus(409);
        // 数据来源锁（与服务商代建同一把）：不能新接表单
        $evil = $config;
        $evil['pages'][0]['sections'][] = ['id' => 'x1', 'type' => 'news_list', 'variant' => 'list', 'props' => [], 'source' => ['system_id' => 99, 'column_id' => 98]];
        $this->putJson($base.'/config', ['config' => $evil, 'reason' => '客户电话要求改名', 'base_hash' => $cfg['base_hash']], $this->verified())
            ->assertStatus(403)->assertJsonPath('code', 'SITE_DELEGATE_SOURCE_FORBIDDEN');
        $rev = (int) $site->fresh()->revision;
        $this->putJson($base.'/config', ['config' => $config, 'reason' => '客户电话要求改名', 'base_hash' => $cfg['base_hash']], $this->verified())
            ->assertOk()->assertJsonPath('data.saved', true);
        $s = $site->fresh();
        $this->assertSame($rev + 1, (int) $s->revision);
        $this->assertSame('代客改过的名字', $s->settings['brand']['name']);
        $this->assertSame('draft', $s->status, '代客调整只改草稿，不发布');
        $this->assertSame('platform', $s->built_by);
        $row = DB::table('site_admin_assists')->where('site_id', $site->id)->first();
        $this->assertSame($g['grant_no'], $row->grant_no);
        $this->assertStringContainsString('brand', (string) $row->summary);

        // 客户在授权管理里看得到平台员工的访问记录，并能撤销；撤销后立即失效
        $logs = $this->getJson('/api/v1/website/delegate/grants/'.$g['grant_no'].'/logs', $this->tenantHeaders(5))->assertOk()->json('data.items');
        $this->assertGreaterThanOrEqual(4, count($logs));
        $this->assertContains(428, array_column($logs, 'status'));
        $this->assertContains(200, array_column($logs, 'status'));
        $list = $this->getJson('/api/v1/website/delegate/grants', $this->tenantHeaders(5))->assertOk()->json('data.items');
        $this->assertSame('platform_staff', $list[0]['grantee_type']);
        $this->patchJson('/api/v1/website/delegate/grants/'.$g['grant_no'], ['allow_direct_publish' => true], $this->tenantHeaders(5))->assertStatus(422);
        $this->postJson('/api/v1/website/delegate/grants/'.$g['grant_no'].'/revoke', ['reason' => '改完了'], $this->tenantHeaders(5))->assertOk();
        $this->getJson($base.'/config', $this->verified())->assertStatus(403)->assertJsonPath('code', 'ASSIST_GRANT_REQUIRED');
        $this->putJson($base.'/config', ['config' => $config, 'reason' => '客户电话要求改名', 'base_hash' => $cfg['base_hash']], $this->verified())->assertStatus(403);
    }

    public function test_assist_save_rejects_invalid_config(): void
    {
        config(['site_admin.assist_require_grant' => false]);
        $site = $this->makeSite(5, 'acme-five');
        $cfg = $this->getJson('/api/v1/website-admin/sites/'.$site->id.'/assist/config', $this->verified())->assertOk()->json('data');
        $bad = $cfg['config'];
        $bad['theme'] = 'no-such-theme-x';
        $this->putJson('/api/v1/website-admin/sites/'.$site->id.'/assist/config', ['config' => $bad, 'reason' => '试一下坏配置', 'base_hash' => $cfg['base_hash']], $this->verified())
            ->assertStatus(422)->assertJsonPath('code', 'SITE_INVALID');
        $this->putJson('/api/v1/website-admin/sites/'.$site->id.'/assist/config', ['config' => [1, 2], 'reason' => '试一下坏配置', 'base_hash' => $cfg['base_hash']], $this->verified())
            ->assertStatus(422);
    }

    public function test_library_endpoints(): void
    {
        $themes = $this->getJson('/api/v1/website-admin/library/themes', $this->adminHeaders())->assertOk()->json('data.items');
        $this->assertNotEmpty($themes);
        $this->assertIsString($themes[0]['key']);
        $this->assertIsArray($themes[0]['swatches']);

        $sections = $this->getJson('/api/v1/website-admin/library/sections', $this->adminHeaders())->assertOk()->json('data.items');
        $this->assertNotEmpty($sections);
        foreach ($sections as $s) {
            $this->assertIsString($s['type']);
            foreach ($s['variants'] as $v) {
                $this->assertIsString($v);
            }
        }
        $type = $sections[0]['type'];
        $this->getJson('/api/v1/website-admin/library/sections/'.$type, $this->adminHeaders())->assertOk()->assertJsonStructure(['data' => ['schema', 'fixture']]);
        $this->getJson('/api/v1/website-admin/library/sections/no_such_type', $this->adminHeaders())->assertStatus(404);
        $this->getJson('/api/v1/website-admin/library/preview?section=no_such_type&variant=x&theme=y', $this->adminHeaders())->assertStatus(404);

        $ind = $this->getJson('/api/v1/website-admin/library/industries', $this->adminHeaders())->assertOk()->json('data.items');
        $this->assertNotEmpty($ind);
        $this->getJson('/api/v1/website-admin/library/industries/'.$ind[0]['code'], $this->adminHeaders())->assertOk()->assertJsonStructure(['data' => ['raw', 'pages']]);
        $this->getJson('/api/v1/website-admin/library/industries/..%2Fetc', $this->adminHeaders())->assertStatus(404);
    }

    public function test_library_preview_renders_with_csp(): void
    {
        $sections = $this->getJson('/api/v1/website-admin/library/sections', $this->adminHeaders())->json('data.items');
        $themes = $this->getJson('/api/v1/website-admin/library/themes', $this->adminHeaders())->json('data.items');
        $s = collect($sections)->first(fn ($x) => $x['has_fixture'] && $x['variants'] !== []);
        if ($s === null) {
            $this->markTestSkipped('没有带 fixture 的区块');
        }
        $r = $this->get('/api/v1/website-admin/library/preview?section='.$s['type'].'&variant='.$s['variants'][0].'&theme='.$themes[0]['key'], $this->adminHeaders());
        $r->assertOk();
        $this->assertStringContainsString("default-src 'none'", (string) $r->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('<', (string) $r->getContent());
    }

    /** RT1：认不出人一律拒绝；查不到提交人的旧单子可以驳回 */
    public function test_unregistered_people_cannot_review(): void
    {
        $site = $this->makeSite(5, 'acme-rt1', ['status' => 'published']);
        $url = '/api/v1/website-admin/sites/'.$site->id.'/status-changes';
        $body = ['action' => 'offline', 'reason' => '涉嫌违规内容'];
        $this->eachBadStaffMap(0, 10, fn (string $why) => $this->assertStaffRefused($this->postJson($url, $body, $this->verified(10)), '提交：'.$why));
        $id = $this->postJson($url, $body, $this->verified(10))->assertStatus(201)->json('data.id');
        $base = '/api/v1/website-admin/status-changes/changes/'.$id;
        $this->eachBadStaffMap(10, 11, fn (string $why) => $this->assertStaffRefused($this->postJson($base.'/approve', [], $this->verified(11)), '复核：'.$why));
        $this->assertFalse(Site::query()->find($site->id)->offline);
        // 网关没带员工号时，也能靠对照表认出同一位员工的另一个账号
        \Jdy2\OpsClient\SameStaff::useMap([10 => 5, 11 => 5, 12 => 6]);
        $this->postJson($base.'/approve', [], $this->verified(11))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        \Jdy2\OpsClient\SameStaff::useMap([12 => 6]);
        $this->postJson($base.'/reject', ['reason' => '提交人没登记'], $this->verified(12))->assertOk()->assertJsonPath('data.status', 'rejected');
    }
}

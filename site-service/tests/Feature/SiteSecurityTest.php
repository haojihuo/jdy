<?php

namespace Tests\Feature;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 契约 §3 安全必测（S1 部分）：跨企业、无 f_website、slug、XSS、留言刷量、静态目录隔离、下线即失效、维护、网关口令 */
class SiteSecurityTest extends TestCase
{
    use SiteCoreSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform($this->rows(2));
    }

    public function test_gateway_token_and_admin_required(): void
    {
        $this->getJson('/api/v1/website/site', ['X-Company-Id' => '101', 'X-User-Id' => '11'])->assertStatus(403);
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders(101, 11, ['X-Site-Gateway-Token' => 'wrong']))->assertStatus(403);
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders(101, 11, ['X-Company-Id' => '0']))->assertStatus(401);
        // 普通成员不能管官网
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders(101, 250))->assertStatus(403)->assertJsonPath('code', 'SITE_ADMIN_ONLY');
        // 平台端：要 X-Platform-Admin + 平台企业
        $this->getJson('/api/v1/website-admin/ping', $this->gatewayHeaders(101, 11, ['X-Platform-Admin' => '1']))->assertStatus(403);
        $this->getJson('/api/v1/website-admin/ping', $this->gatewayHeaders(1, 11))->assertStatus(403);
        $this->getJson('/api/v1/website-admin/ping', $this->platformHeaders())->assertOk();
    }

    public function test_cross_company_isolation(): void
    {
        [$a, $ca] = $this->openSite(101);
        [$b] = $this->openSite(102);
        // 企业号只认网关头：请求体 / 查询串里的 company_id 不起作用
        $this->getJson('/api/v1/website/site?company_id=102', $this->gatewayHeaders(101))->assertJsonPath('data.site.id', $a['id']);
        $cfg = $this->richConfig($ca);
        $this->putJson('/api/v1/website/site/config', ['config' => $cfg, 'company_id' => 102], $this->gatewayHeaders(101))->assertOk();
        $this->assertSame(1, (int) Site::query()->find($b['id'])->revision);
        // 别家的素材 / 版本访问不到
        $this->publish(101)->assertStatus(201);
        $this->getJson('/api/v1/website/versions/1', $this->gatewayHeaders(102))->assertStatus(404);
        $assetId = DB::table('site_assets')->insertGetId(['site_id' => $a['id'], 'company_id' => 101, 'kind' => 'image', 'name' => 'x', 'mime' => 'image/png', 'bytes' => 1, 'sha256' => str_repeat('a', 64), 'path' => $a['id'].'/media/x.png', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson('/api/v1/website/assets/'.$assetId, [], $this->gatewayHeaders(102))->assertStatus(404);
        $this->assertDatabaseHas('site_assets', ['id' => $assetId, 'deleted_at' => null]);
    }

    public function test_f_website_blocks_writes_only(): void
    {
        $this->fakePlatform($this->rows(1), [], false, ['f_website' => 0]);
        $this->postJson('/api/v1/website/site', [], $this->gatewayHeaders())->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders())->assertStatus(404);
        $this->getJson('/api/v1/website/catalog/sections', $this->gatewayHeaders())->assertOk();
        // 有套餐时能开站；降级后草稿能看、能撤回，不能改不能发布
        $this->fakePlatform($this->rows(1), [], false, ['f_website' => 1]);
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $this->fakePlatform($this->rows(1), [], false, ['f_website' => 0]);
        app(\App\Support\Billing\BillingClient::class)->forget(101);
        $this->saveConfig($this->richConfig($config))->assertStatus(403);
        $this->publish()->assertStatus(403);
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders())->assertOk();
        $this->postJson('/api/v1/website/unpublish', [], $this->gatewayHeaders())->assertOk();
    }

    public function test_xss_is_escaped_everywhere(): void
    {
        [, $config] = $this->openSite();
        $c = $this->richConfig($config);
        $c['brand'] = ['name' => '"><script>alert(1)</script>'];
        $c['pages'][0]['sections'][0]['props']['title'] = '<img src=x onerror=alert(1)>';
        $c['pages'][0]['sections'][0]['props']['body'] = '<p onclick="x()">ok<script>alert(2)</script><a href="javascript:alert(3)">j</a><a href="page:about">in</a><iframe src="https://e.com"></iframe></p>';
        $this->saveConfig($c)->assertOk();
        // javascript: 之类的链接直接不收
        $bad = $c;
        $bad['pages'][0]['sections'][0]['props']['link'] = 'javascript:alert(1)';
        $this->saveConfig($bad)->assertStatus(422);
        $bad['pages'][0]['sections'][0]['props']['link'] = '//evil.com/x';
        $this->saveConfig($bad)->assertStatus(422);
        // 表单数据里的脚本
        $this->fakePlatform([['mongo_instance_id' => 'r1', 'root_values' => ['f_t' => '<script>alert(4)</script>', 'f_b' => '<img src=x onerror=alert(5)><b>粗</b>']]]);
        $this->publish()->assertStatus(201);
        $live = $this->live('site101');
        foreach ([$live.'/index.html', $live.'/item/r1/index.html', $live.'/about/index.html'] as $f) {
            $html = file_get_contents($f);
            $this->assertStringNotContainsString('<script>alert', $html, $f);
            // 转义后的文字（&lt;img … onerror=…&gt;）无害；不许的是真正的标签属性
            $this->assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son(error|click|load)\s*=/i', $html, $f);
            $this->assertStringNotContainsString('javascript:', $html, $f);
            $this->assertStringNotContainsString('<iframe', $html, $f);
        }
        $home = file_get_contents($live.'/index.html');
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $home);
        $this->assertStringContainsString('href="./about/"', $home, '富文本里的站内链接也转成相对地址');
        $this->assertStringContainsString('<b>粗</b>', file_get_contents($live.'/item/r1/index.html'));
    }

    public function test_static_dir_isolation(): void
    {
        [$a, $ca] = $this->openSite(101);
        [$b, $cb] = $this->openSite(102);
        $this->saveConfig($this->richConfig($ca), 101)->assertOk();
        $this->saveConfig($this->richConfig($cb), 102)->assertOk();
        $this->publish(101)->assertStatus(201);
        // 只有发布了的站点出现在 _live；草稿不落盘
        $this->assertSame(['site101'], array_map('basename', glob($this->publishRoot.'/_live/*')));
        $this->assertDirectoryDoesNotExist($this->publishRoot.'/'.$b['id'].'/current');
        // 软链只指向自己的版本目录
        $this->assertSame(realpath($this->publishRoot.'/'.$a['id'].'/v1'), realpath($this->live('site101')));
        // 页面路径不能逃出站点目录
        $evil = $this->richConfig($ca);
        $evil['pages'][1]['path'] = '../102';
        $this->saveConfig($evil, 101)->assertStatus(422);
        $evil['pages'][1]['path'] = '_live';
        $this->saveConfig($evil, 101)->assertStatus(422);
        // 构建目录、版本目录不能被外部路径影响
        $fs = app(\App\Site\Publish\PublishFs::class);
        $this->expectException(\App\Site\Support\SiteException::class);
        $fs->write($this->publishRoot.'/'.$a['id'].'/v1', '../../escape.txt', 'x');
    }

    public function test_offline_takes_effect_immediately_and_restore(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $site = Site::query()->first();
        $life = app(\App\Site\Publish\SiteLifecycle::class);
        $life->takeOffline($site, SiteActor::platform(1, 1), '违规内容');
        $this->assertFalse(file_exists($this->live('site101')));
        $this->get('/site-api/v1/fallback?slug=site101&path=')->assertStatus(404)->assertSee('网站已关闭');
        $this->publish()->assertStatus(409)->assertJsonPath('code', 'SITE_OFFLINE');
        $this->postJson('/api/v1/website/versions/1/rollback', [], $this->gatewayHeaders())->assertStatus(409);
        $key = $site->public_key;
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['phone' => '13800000000'], 'hp' => ''])->assertStatus(404);
        $life->restore($site->refresh(), SiteActor::platform(1, 1), '整改完成');
        $this->assertTrue(is_link($this->live('site101')));
    }

    public function test_suspended_company_goes_to_maintenance_and_back(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $this->fakePlatform($this->rows(2), [101 => 'suspended']);
        $this->artisan('site:tick --no-refresh')->assertSuccessful();
        $this->assertFalse(file_exists($this->live('site101')));
        $this->get('/site-api/v1/fallback?slug=site101')->assertStatus(503)->assertSee('维护');
        $this->assertTrue((bool) Site::query()->value('maintenance'));
        $this->fakePlatform($this->rows(2));
        $this->artisan('site:tick --no-refresh')->assertSuccessful();
        $this->assertTrue(is_link($this->live('site101')));
        // 欠费冻结也进维护
        $this->fakePlatform($this->rows(2), [], false, ['f_website' => 1]);
        $this->fp['billingStatus'] = 'FROZEN';
        app(\App\Support\Billing\BillingClient::class)->forget(101);
        $this->artisan('site:tick --no-refresh')->assertSuccessful();
        $this->assertTrue((bool) Site::query()->value('maintenance'));
    }

    public function test_lead_flooding_defenses(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $key = Site::query()->value('public_key');
        $url = "/site-api/v1/s/{$key}/leads";
        // 正常：写进企业指定表单，创建人 = 站点负责人
        $this->postJson($url, ['page' => 'home', 'fields' => ['name' => '张三', 'phone' => '13800000000', 'message' => '<b>hi</b>', 'hack' => 'x'], 'hp' => ''], ['REMOTE_ADDR' => '10.0.0.1'])
            ->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertCount(1, $this->formWrites);
        $w = $this->formWrites[0];
        $this->assertSame(907, $w['body']['definition_id']);
        $this->assertEquals(['f_name' => '张三', 'f_phone' => '13800000000', 'f_msg' => '<b>hi</b>', 'f_src' => '官网'], (array) $w['body']['root_values']);
        $this->assertSame(['11'], $w['headers']['X-User-Id']);
        // 蜂罐（S2 表单里叫 website）：假成功，不写
        $this->post($url, ['fields' => ['phone' => '13900000000'], 'website' => 'http://spam'], ['REMOTE_ADDR' => '10.0.0.2', 'Accept' => 'application/json'])->assertOk();
        $this->assertCount(1, $this->formWrites);
        // 格式不对
        $this->postJson($url, ['fields' => ['phone' => 'abc<script>']], ['REMOTE_ADDR' => '10.0.0.3'])->assertStatus(422);
        // 同 IP 每分钟 3 次
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url, ['fields' => ['phone' => '1380000000'.$i]], ['REMOTE_ADDR' => '10.0.0.4'])->assertOk();
        }
        $this->postJson($url, ['fields' => ['phone' => '13800000009']], ['REMOTE_ADDR' => '10.0.0.4'])->assertOk();
        $this->postJson($url, ['fields' => ['phone' => '13800000008']], ['REMOTE_ADDR' => '10.0.0.4'])->assertStatus(429);
        // 每站每日上限（配置 5）：已 4 条
        $this->postJson($url, ['fields' => ['phone' => '13700000001']], ['REMOTE_ADDR' => '10.0.0.5'])->assertOk();
        $this->postJson($url, ['fields' => ['phone' => '13700000002']], ['REMOTE_ADDR' => '10.0.0.6'])->assertStatus(429)->assertJsonPath('code', 'SITE_LEAD_DAILY_LIMIT');
        $this->assertSame(5, DB::table('site_leads_log')->where('status', 'ok')->count());
        // 日志不存原文
        $this->assertSame(0, DB::table('site_leads_log')->whereNotNull('payload_enc')->count());
    }

    public function test_lead_pending_when_forms_down_then_retried(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $key = Site::query()->value('public_key');
        $this->fakePlatform($this->rows(2), [], true);
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['phone' => '13800000000']])->assertOk()->assertJsonPath('data.status', 'pending');
        $row = DB::table('site_leads_log')->first();
        $this->assertNotNull($row->payload_enc);
        $this->assertStringNotContainsString('13800000000', (string) $row->payload_enc);
        DB::table('site_leads_log')->update(['updated_at' => now()->subMinutes(5)]);
        $this->fakePlatform($this->rows(2));
        $this->artisan('site:tick --no-refresh')->assertSuccessful();
        $this->assertSame('ok', DB::table('site_leads_log')->value('status'));
        $this->assertNull(DB::table('site_leads_log')->value('payload_enc'));
        $this->assertCount(1, $this->formWrites);
    }

    public function test_unpublished_and_unknown_sites_are_not_public(): void
    {
        [$s] = $this->openSite();
        $key = Site::query()->value('public_key');
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['phone' => '13800000000']])->assertStatus(404);
        $this->postJson('/site-api/v1/s/'.str_repeat('a', 20).'/leads', ['fields' => ['phone' => '13800000000']])->assertStatus(404);
        $this->get('/site-api/v1/fallback?slug=../../etc')->assertStatus(404);
        $this->get('/site-api/v1/fallback?slug=site101')->assertStatus(404)->assertSee('未发布');
    }

    public function test_custom_css_only_for_operators(): void
    {
        [, $config] = $this->openSite();
        $c = $this->richConfig($config);
        $this->saveConfig($c)->assertOk();   // 数据来源只能企业自己接（XK），平台只改样式
        $c['custom_css'] = '.a{color:red}';
        $this->saveConfig($c)->assertStatus(422);
        $site = Site::query()->first();
        app(\App\Site\SiteService::class)->saveConfig($site, SiteActor::platform(1, 1), $c);
        $this->assertSame('.a{color:red}', $site->refresh()->settings['custom_css']);
        // 企业再保存不会把平台写的 css 弄丢，也改不了
        $c2 = $this->richConfig($config) + ['custom_css' => '.a{color:red}'];
        $this->saveConfig($c2)->assertOk();
        $c2['custom_css'] = 'body{background:url(https://evil.com/x)}';
        $this->saveConfig($c2)->assertStatus(422);
        $this->assertSame('platform', $site->refresh()->built_by);
    }
}

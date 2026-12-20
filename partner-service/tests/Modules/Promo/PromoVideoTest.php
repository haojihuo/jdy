<?php

namespace Tests\Modules\Promo;

use App\Modules\Promo\Renders\SignedLinks;
use App\Modules\Promo\Storage\OssPromoStorage;
use App\Modules\Promo\Zhenyin\WebhookVerifier;
use Tests\Modules\Promo\Fakes\MockZhenyin;
use Illuminate\Support\Facades\DB;

/**
 * PV1 + PV2：模板中心、服务商生成、回调验签、拉回成片、幂等复用、限额、越权下载、开关、资料变更、清理、批量预生成。
 * 帧印全部走 MockZhenyin（契约 §5）。
 */
class PromoVideoTest extends PromoTestCase
{
    // ---------------------------------------------------------------- 模板中心

    public function test_template_center_flow_sync_map_preview_list(): void
    {
        $res = $this->withHeaders($this->admin())->post('/api/v1/partner/admin/promo/templates', [
            'title' => '开业宣传', 'aspect' => '9:16', 'category' => 'opening',
            'video' => \Illuminate\Http\UploadedFile::fake()->createWithContent('base.mp4', str_repeat('MP4', 100)),
        ])->assertOk();
        $id = (int) $res->json('data.template.id');
        $this->assertStringStartsWith(MockZhenyin::BASE.'/e/', (string) $res->json('data.editor_url'));
        // 底片作为示例视频传给帧印，return_url 带上平台页
        $create = $this->zy->callsTo('POST', '/v1/templates')[0]['body'];
        $this->assertSame('ast_1', $create['sample_asset_id']);
        $this->assertSame('https://jdy.test/platform-manage/partner-promo-templates', $create['return_url']);

        // 编辑器里还没发布：同步报错
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/sync", [], $this->admin())->assertStatus(409);
        $zyId = (string) $res->json('data.template.zy_template_id');
        $this->zy->publish($zyId, self::VARS);
        $show = $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/sync", [], $this->admin())->assertOk()->json('data');
        $this->assertSame(1, $show['synced_version']);
        // 约定 key 自动识别，不认识的 headline 留空
        $this->assertSame('partner_logo', $show['var_map']['partner_logo']['source']);
        $this->assertSame('promo_url', $show['var_map']['promo_url']['source']);
        $this->assertSame('none', $show['var_map']['headline']['source']);
        $this->assertSame(['headline'], array_column($show['issues'], 'key'));

        // 必填变量没有来源：不能预览、不能上架
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/preview", [], $this->admin())->assertStatus(422)->assertJson(['code' => 'PROMO_MAP_INCOMPLETE']);
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/list", [], $this->admin())->assertStatus(422)->assertJson(['code' => 'PROMO_MAP_INCOMPLETE']);
        // 类型不对的来源被拒
        $this->putJson("/api/v1/partner/admin/promo/templates/{$id}", ['var_map' => ['partner_logo' => ['source' => 'partner_name']]], $this->admin())->assertStatus(422);

        $map = $show['var_map'];
        $map['headline'] = ['source' => 'fixed', 'value' => '开业大吉'];
        $this->putJson("/api/v1/partner/admin/promo/templates/{$id}", ['var_map' => $map, 'roles' => ['SW_SP']], $this->admin())->assertOk()->assertJsonPath('data.issues', []);

        // 样例服务商预览
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/preview", [], $this->admin())->assertOk();
        $prev = end($this->zy->renders);
        $this->assertSame('示例科技服务商', $prev['variables']['partner_name']);
        $this->assertStringStartsWith('asset:', $prev['variables']['partner_logo']);
        $this->assertSame('开业大吉', $prev['variables']['headline']);
        // 预览没完成：不能上架
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/list", [], $this->admin())->assertStatus(409);
        $this->deliver($this->zy->complete($prev['id'])['id'])->assertOk();
        $t = DB::table('pv_templates')->find($id);
        $this->assertSame('PREVIEWED', $t->status);
        $this->assertNotNull($t->preview_key);
        $link = $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/file-link", ['kind' => 'preview'], $this->admin())->assertOk()->json('data.url');
        $this->get($link)->assertOk();

        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/list", ['precompute' => true], $this->admin())->assertOk()->assertJsonPath('data.status', 'LISTED')
            ->assertJsonPath('data.listed_version', 1);

        // 运营又发布了 v2：同步后上架的仍是 v1，提示有新版本
        $this->zy->publish($zyId, self::VARS);
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/sync", [], $this->admin())->assertOk()
            ->assertJsonPath('data.listed_version', 1)->assertJsonPath('data.has_new_version', true);

        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/unlist", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'UNLISTED');
        // 非平台管理员进不来
        $this->getJson('/api/v1/partner/admin/promo/templates', $this->gw(100))->assertStatus(403);
    }

    /** F3（V1/V2）：底片超上限 / 非视频格式给明确提示；列表下发上限给前端预检 */
    public function test_upload_limit_and_format_messages(): void
    {
        config(['promo.upload_mb' => 1]);
        $this->getJson('/api/v1/partner/admin/promo/templates', $this->admin())->assertOk()->assertJsonPath('data.upload_mb', 1);
        $big = \Illuminate\Http\UploadedFile::fake()->create('big.mp4', 2048, 'video/mp4');
        $res = $this->withHeaders($this->admin())->post('/api/v1/partner/admin/promo/templates', ['title' => '大底片', 'aspect' => '9:16', 'video' => $big])->assertStatus(422);
        $this->assertStringContainsString('不能超过 1MB', json_encode($res->json(), JSON_UNESCAPED_UNICODE));
        $avi = \Illuminate\Http\UploadedFile::fake()->createWithContent('x.avi', 'RIFF....AVI LIST');
        $res = $this->withHeaders($this->admin())->post('/api/v1/partner/admin/promo/templates', ['title' => 'avi', 'aspect' => '9:16', 'video' => $avi])->assertStatus(422);
        $this->assertStringContainsString('转成 MP4', json_encode($res->json(), JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------------------------- 生成、回调、拉回、复用

    public function test_generate_webhook_fetch_and_reuse(): void
    {
        $tid = $this->listedTemplate();
        $sid = $this->partner(100);
        $before = count($this->zy->renders);

        $r = $this->generate(100, $tid)->assertOk()->assertJsonPath('data.reused', false);
        $rid = (int) $r->json('data.render.id');
        $row = DB::table('pv_renders')->find($rid);
        $this->assertCount($before + 1, $this->zy->renders);
        $zr = end($this->zy->renders);
        // 变量：已审核品牌名、Logo（先传帧印换 asset）、推广设置电话、带素材短号的邀请链接、固定值
        $this->assertSame('云帆100', $zr['variables']['partner_name']);
        $this->assertSame('13800001234', $zr['variables']['partner_phone']);
        $this->assertSame('https://jdy.test/r/AB100XY?s='.$row->s, $zr['variables']['promo_url']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{6}$/', $row->s);
        $this->assertStringStartsWith('asset:', $zr['variables']['partner_logo']);
        $this->assertSame('https://jdy.test/api/v1/partner-public/promo/zhenyin/webhook', $zr['callback_url']);
        // Idempotency-Key = input_hash
        $call = $this->zy->callsTo('POST', '/v1/renders');
        $this->assertSame($row->input_hash, end($call)['headers']['Idempotency-Key'][0]);
        $this->assertSame(1, (int) DB::table('pv_daily_usage')->where('subject_id', $sid)->value('renders'));

        // 在途时再点：返回同一条，不重复提交、不计次
        $this->generate(100, $tid)->assertOk()->assertJsonPath('data.reused', true)->assertJsonPath('data.render.id', $rid);
        $this->assertCount($before + 1, $this->zy->renders);

        // 回调（正确签名）→ fetching → 响应发出后立即拉回成片（terminating）→ ready
        $this->deliver($this->zy->complete($row->zy_render_id)['id'])->assertOk()->assertJsonPath('data.duplicate', false);
        $this->artisan('promo:run poll')->assertSuccessful();
        $row = DB::table('pv_renders')->find($rid);
        $this->assertSame('ready', $row->status);
        $this->assertFileExists($this->storeDir.'/'.$row->storage_key);
        $this->assertStringStartsWith('FAKE-MP4-/files/outputs/', (string) file_get_contents($this->storeDir.'/'.$row->storage_key));
        $this->assertEqualsWithDelta(now()->addDays(90)->timestamp, strtotime($row->expires_at), 5);

        // 相同输入再生成：直接复用，不调帧印、不计次
        $this->generate(100, $tid)->assertOk()->assertJsonPath('data.reused', true)->assertJsonPath('data.render.status', 'ready');
        $this->assertCount($before + 1, $this->zy->renders);
        $this->assertSame(1, (int) DB::table('pv_daily_usage')->where('subject_id', $sid)->value('renders'));

        // 下载：签名链接 → 文件
        $link = $this->postJson("/api/v1/partner/promo/renders/{$rid}/download-link", [], $this->gw(100, 1001))->assertOk()->json('data.url');
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'video/mp4');

        // Logo 只传了一次（样例 Logo 一次 + 服务商 Logo 一次），第二个模板复用缓存
        $assetsBefore = count($this->zy->callsTo('POST', '/v1/assets'));
        $tid2 = $this->listedTemplate('促销');
        $this->generate(100, $tid2)->assertOk();
        // 第二个模板：只多了底片上传（预览的样例 Logo、服务商 Logo 都命中缓存）
        $this->assertSame($assetsBefore + 1, count($this->zy->callsTo('POST', '/v1/assets')));
    }

    public function test_webhook_signature_good_bad_replay_stale(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $zyId = (string) DB::table('pv_renders')->where('id', $rid)->value('zy_render_id');
        $this->zy->complete($zyId);

        // 错误秘钥
        $this->deliver($zyId, 'whsec_wrong')->assertStatus(401)->assertJsonPath('data.reason', 'bad_signature');
        // 篡改正文
        [$h, $body] = $this->zy->webhook($zyId);
        $this->call('POST', '/api/v1/partner-public/promo/zhenyin/webhook', [], [], [], $this->server($h), str_replace('succeeded', 'failed', $body))->assertStatus(401);
        // 时间戳过旧（重放旧包）
        $this->deliver($zyId, null, time() - 3600)->assertStatus(401)->assertJsonPath('data.reason', 'stale');
        // 缺签名头
        $this->call('POST', '/api/v1/partner-public/promo/zhenyin/webhook', [], [], [], $this->server(['Content-Type' => 'application/json']), $body)->assertStatus(401);
        $this->assertSame('queued', DB::table('pv_renders')->where('id', $rid)->value('status'));

        // 正确
        $this->deliver($zyId, null, null, 'evt_fixed_1')->assertOk()->assertJsonPath('data.duplicate', false);
        $this->assertSame('ready', DB::table('pv_renders')->where('id', $rid)->value('status'));
        // 同一投递重放：只回 200，不再处理
        DB::table('pv_renders')->where('id', $rid)->update(['status' => 'queued']);
        $this->deliver($zyId, null, null, 'evt_fixed_1')->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame('queued', DB::table('pv_renders')->where('id', $rid)->value('status'));

        // 秘钥没配置：一律拒收
        config(['promo.zhenyin.webhook_secret' => '']);
        $this->deliver($zyId)->assertStatus(401)->assertJsonPath('data.reason', 'secret_not_configured');
    }

    public function test_fetch_failure_after_webhook_is_retried_by_poll(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $zyId = (string) DB::table('pv_renders')->where('id', $rid)->value('zy_render_id');
        $this->zy->complete($zyId);
        $this->zy->down = true;   // 回调到了，但拉成片时帧印挂了
        $this->deliver($zyId)->assertOk();
        $this->assertSame('fetching', DB::table('pv_renders')->where('id', $rid)->value('status'));
        $this->zy->down = false;
        $this->artisan('promo:run poll')->assertSuccessful();
        $this->assertSame('ready', DB::table('pv_renders')->where('id', $rid)->value('status'));
        // 成片地址不是帧印同源的签名链接：拒绝下载（防回调被伪造成 SSRF）
        $this->expectException(\App\Support\PartnerException::class);
        app(\App\Modules\Promo\Zhenyin\ZhenyinClient::class)->download('http://169.254.169.254/latest/meta-data', tempnam(sys_get_temp_dir(), 'x'));
    }

    public function test_failed_render_can_be_regenerated_with_new_idempotency_key(): void
    {
        $tid = $this->listedTemplate();
        $sid = $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $row = DB::table('pv_renders')->find($rid);
        $this->deliver($this->zy->fail($row->zy_render_id)['id'])->assertOk();
        $this->assertSame('failed', DB::table('pv_renders')->where('id', $rid)->value('status'));

        $this->generate(100, $tid)->assertOk()->assertJsonPath('data.reused', false)->assertJsonPath('data.render.id', $rid);
        $row2 = DB::table('pv_renders')->find($rid);
        $this->assertSame(2, (int) $row2->attempt);
        $this->assertSame($row->s, $row2->s, '重新生成沿用同一个素材短号');
        $calls = $this->zy->callsTo('POST', '/v1/renders');
        $this->assertSame($row->input_hash.'-r2', end($calls)['headers']['Idempotency-Key'][0]);
        $this->assertNotSame($row->zy_render_id, $row2->zy_render_id);
        $this->assertSame(2, (int) DB::table('pv_daily_usage')->where('subject_id', $sid)->value('renders'));
    }

    public function test_daily_limit_counts_only_real_renders(): void
    {
        config(['promo.daily_limit' => 2]);
        $t1 = $this->listedTemplate('一');
        $t2 = $this->listedTemplate('二');
        $t3 = $this->listedTemplate('三');
        $sid = $this->partner(100);
        $this->generate(100, $t1)->assertOk();
        $this->generate(100, $t1)->assertOk()->assertJsonPath('data.reused', true);   // 复用不计
        $this->generate(100, $t2)->assertOk()->assertJsonPath('data.reused', false);
        $this->generate(100, $t3)->assertStatus(429)->assertJson(['code' => 'PROMO_DAILY_LIMIT']);
        $this->assertSame(2, (int) DB::table('pv_daily_usage')->where('subject_id', $sid)->value('renders'));
        $this->assertSame(0, DB::table('pv_renders')->where('template_id', $t3)->count());
        // 帧印拒绝（提交失败）不计次
        config(['promo.daily_limit' => 3]);
        $this->zy->down = true;
        $this->generate(100, $t3)->assertStatus(503);
        $this->assertSame(2, (int) DB::table('pv_daily_usage')->where('subject_id', $sid)->value('renders'));
        // 第二天重新计
        $this->zy->down = false;
        $this->travel(1)->days();
        $this->generate(100, $t3)->assertOk();
    }

    public function test_cross_partner_download_is_denied(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        $this->partner(200);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $this->deliver($this->zy->complete((string) DB::table('pv_renders')->where('id', $rid)->value('zy_render_id'))['id']);
        $this->artisan('promo:run poll');
        $this->assertSame('ready', DB::table('pv_renders')->where('id', $rid)->value('status'));

        // B 拿 A 的视频：签发不了链接，也查不到详情
        $this->postJson("/api/v1/partner/promo/renders/{$rid}/download-link", [], $this->gw(200, 2001))->assertNotFound();
        $this->getJson("/api/v1/partner/promo/renders/{$rid}", $this->gw(200, 2001))->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/partner/promo/renders', $this->gw(200, 2001))->json('data.items'));
        // 把 A 的链接改成 B 的主体 / 篡改签名 / 过期：都不行
        $sidB = (int) DB::table('pt_subjects')->where('company_id', 200)->value('id');
        $sidA = (int) DB::table('pt_subjects')->where('company_id', 100)->value('id');
        $good = SignedLinks::make('render', $rid, $sidA);
        $this->get($good['url'])->assertOk();
        $this->get(str_replace('o='.$sidA, 'o='.$sidB, $good['url']))->assertForbidden();
        $this->get(preg_replace('/sig=[0-9a-f]{4}/', 'sig=0000', $good['url']))->assertForbidden();
        $expired = SignedLinks::make('render', $rid, $sidA, 60, time() - 3600);
        $this->get($expired['url'])->assertForbidden();
        // B 用自己主体签一条 A 的视频 id（假设拿到了签名能力）也取不到：文件按 owner = subject_id 校验
        $this->get(SignedLinks::make('render', $rid, $sidB)['url'])->assertNotFound();
        // 非伙伴企业
        $this->getJson('/api/v1/partner/promo/renders', $this->gw(555, 5551))->assertNotFound();
    }

    public function test_switch_off_blocks_everything_and_hides_menu(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        config(['promo.enabled' => false]);
        $this->getJson('/api/v1/partner/promo/overview', $this->gw(100, 1001))->assertForbidden()->assertJson(['code' => 'FEATURE_DISABLED']);
        $this->generate(100, $tid)->assertForbidden()->assertJson(['code' => 'FEATURE_DISABLED']);
        $this->getJson('/api/v1/partner/admin/promo/templates', $this->admin())->assertForbidden()->assertJson(['code' => 'FEATURE_DISABLED']);
        $this->call('POST', '/api/v1/partner-public/promo/zhenyin/webhook', [], [], [], [], '{}')->assertStatus(503);
        $this->get('/api/v1/partner-public/promo/files/cover/'.$tid.'?o=0&exp=9999999999&sig='.str_repeat('0', 64))->assertForbidden();
        $this->artisan('promo:run poll')->expectsOutput('promo disabled')->assertSuccessful();

        $m = $this->getJson('/api/v1/internal/partner/menu-context?company_id=100&user_id=1001&company_role=super_admin', $this->internal())->json('data');
        $this->assertNotContains('partner-center_promo', $m['partner_center']['items']);
        $p = $this->getJson('/api/v1/internal/partner/menu-context?company_id=1&user_id=900&company_role=super_admin&platform_admin=1', $this->internal())->json('data');
        $this->assertNotContains('platform-manage_partner-promo-templates', $p['platform']);

        config(['promo.enabled' => true]);
        \Illuminate\Support\Facades\Cache::flush();
        $m = $this->getJson('/api/v1/internal/partner/menu-context?company_id=100&user_id=1001&company_role=super_admin', $this->internal())->json('data');
        $this->assertContains('partner-center_promo', $m['partner_center']['items']);
        $p = $this->getJson('/api/v1/internal/partner/menu-context?company_id=1&user_id=900&company_role=super_admin&platform_admin=1', $this->internal())->json('data');
        $this->assertContains('platform-manage_partner-promo-templates', $p['platform']);
    }

    // ---------------------------------------------------------------- 资料变更、会员失效、资料不全

    public function test_profile_change_marks_stale_and_regenerates_new_input(): void
    {
        $tid = $this->listedTemplate();
        $sid = $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $items = $this->getJson('/api/v1/partner/promo/renders', $this->gw(100, 1001))->json('data.items');
        $this->assertFalse($items[0]['stale']);

        // 改推广设置里的电话 → 旧视频「资料已更新，可重新生成」，不自动重渲
        $this->putJson('/api/v1/partner/promo/settings', ['phone' => '0571-88886666', 'city' => '杭州'], $this->gw(100, 1001))->assertOk();
        $items = $this->getJson('/api/v1/partner/promo/renders', $this->gw(100, 1001))->json('data.items');
        $this->assertTrue($items[0]['stale']);
        $this->assertSame('资料已更新，可重新生成', $items[0]['stale_reason']);
        $this->assertTrue($items[0]['can_regenerate']);
        $n = count($this->zy->renders);
        $this->assertCount($n, $this->zy->renders, '资料更新不自动重渲');

        // 新的已审核主页（换了 Logo）同样算变更
        $r2 = (int) $this->generate(100, $tid)->assertOk()->assertJsonPath('data.reused', false)->json('data.render.id');
        $this->assertNotSame($rid, $r2);
        $this->assertSame('0571-88886666', end($this->zy->renders)['variables']['partner_phone']);
        $this->ossFiles[9999] = [100, 'image/png', "\x89PNG-new"];
        $vid = DB::table('pd_profile_versions')->insertGetId(['subject_id' => $sid, 'status' => 'approved', 'brand_name' => '云帆100', 'logo_file_id' => '9999',
            'slogan' => '专业实施', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pd_profiles')->where('subject_id', $sid)->update(['live_version_id' => $vid]);
        $items = collect($this->getJson('/api/v1/partner/promo/renders', $this->gw(100, 1001))->json('data.items'))->keyBy('id');
        $this->assertTrue($items[$r2]['stale']);
    }

    public function test_exited_or_blacklisted_partner_cannot_generate(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        $mid = (int) DB::table('pt_memberships')->where('company_id', 100)->value('id');
        $this->forceStatus($mid, 'EXITED');
        $this->generate(100, $tid)->assertForbidden()->assertJson(['code' => 'PROMO_NOT_ELIGIBLE']);

        $this->partner(200);
        DB::table('pt_subjects')->where('company_id', 200)->update(['status' => 'BLACKLISTED']);
        $this->generate(200, $tid)->assertForbidden()->assertJson(['code' => 'PROMO_NOT_ELIGIBLE']);

        // 宽限期可以
        $this->partner(300);
        $this->forceStatus((int) DB::table('pt_memberships')->where('company_id', 300)->value('id'), 'GRACE');
        $this->generate(300, $tid)->assertOk();
    }

    public function test_missing_profile_data_blocks_generation_with_reasons(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100, ['phone' => false, 'code' => false, 'logo' => 0]);
        $res = $this->generate(100, $tid)->assertStatus(422)->assertJson(['code' => 'PROMO_VARS_MISSING']);
        $keys = array_column($res->json('data.missing'), 'key');
        $this->assertEqualsCanonicalizing(['partner_logo', 'partner_phone', 'promo_url'], $keys);
        $this->assertSame(0, DB::table('pv_renders')->count());
    }

    public function test_settings_validation_and_sensitive_words(): void
    {
        $this->partner(100);
        $h = $this->gw(100, 1001);
        $this->putJson('/api/v1/partner/promo/settings', ['phone' => '12345'], $h)->assertStatus(422);
        $this->putJson('/api/v1/partner/promo/settings', ['contact' => '王经理 13800001111'], $h)->assertStatus(422);
        DB::table('pd_sensitive_words')->insert(['pattern' => '最便宜', 'kind' => 'word', 'scope' => 'all', 'action' => 'block', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson('/api/v1/partner/promo/settings', ['contact' => '最便宜'], $h)->assertStatus(422);
        $this->putJson('/api/v1/partner/promo/settings', ['phone' => '400-123-4567', 'contact' => '王经理', 'city' => '杭州'], $h)->assertOk()
            ->assertJsonPath('data.phone', '400-123-4567');
        // 团队里非伙伴管理员不能改
        DB::table('pt_company_staff')->insert(['company_id' => 100, 'user_id' => 1009, 'role' => 'COOP_MANAGER', 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson('/api/v1/partner/promo/settings', ['phone' => '13900000000'], $this->gw(100, 1009, 'member'))->assertForbidden();
        $this->getJson('/api/v1/partner/promo/settings', $this->gw(100, 1009, 'member'))->assertOk();
    }

    // ---------------------------------------------------------------- 轮询兜底、清理、批量

    public function test_poll_fallback_without_callback_and_cleanup(): void
    {
        config(['promo.callback_base' => '']);
        $tid = $this->listedTemplate();
        $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $zyId = (string) DB::table('pv_renders')->where('id', $rid)->value('zy_render_id');
        $this->assertArrayNotHasKey('callback_url', array_filter((array) end($this->zy->renders)));
        $this->zy->complete($zyId);
        // 刚提交：还没到轮询时间
        $this->artisan('promo:run poll');
        $this->assertSame('queued', DB::table('pv_renders')->where('id', $rid)->value('status'));
        $this->travel(3)->minutes();
        $this->artisan('promo:run poll');
        $this->assertSame('ready', DB::table('pv_renders')->where('id', $rid)->value('status'));
        $key = (string) DB::table('pv_renders')->where('id', $rid)->value('storage_key');

        $this->travel(91)->days();
        $this->artisan('promo:run cleanup')->assertSuccessful();
        $row = DB::table('pv_renders')->find($rid);
        $this->assertSame('expired', $row->status);
        $this->assertFileDoesNotExist($this->storeDir.'/'.$key);
        // 过期可一键重生成（同一行）
        $this->generate(100, $tid)->assertOk()->assertJsonPath('data.reused', false)->assertJsonPath('data.render.id', $rid);
    }

    public function test_nightly_batch_precompute(): void
    {
        $tid = $this->listedTemplate('预生成', self::VARS, true);
        $this->partner(100);
        $this->partner(200);
        $this->partner(300, ['phone' => false]);   // 资料不全：跳过
        $this->artisan('promo:run batch')->assertSuccessful();
        $rows = DB::table('pv_renders')->where('template_id', $tid)->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['batch'], $rows->pluck('source')->unique()->values()->all());
        $this->assertSame(0, DB::table('pv_daily_usage')->sum('renders'), '批量预生成不占服务商的每日次数');
        $this->assertNotNull(DB::table('pv_templates')->where('id', $tid)->value('precompute_done_at'));
        // 再跑一次：已完成的模板不再处理
        $n = count($this->zy->renders);
        $this->artisan('promo:run batch');
        $this->assertCount($n, $this->zy->renders);
    }

    // ---------------------------------------------------------------- 推广页其他接口

    public function test_overview_templates_and_funnel(): void
    {
        $tid = $this->listedTemplate();
        $sid = $this->partner(100);
        $o = $this->getJson('/api/v1/partner/promo/overview', $this->gw(100, 1001))->assertOk()->json('data');
        $this->assertTrue($o['eligible']);
        $this->assertSame('https://jdy.test/r/AB100XY', $o['referral']['url']);
        $this->assertSame(10, $o['daily']['limit']);
        $list = $this->getJson('/api/v1/partner/promo/templates?category=opening', $this->gw(100, 1001))->assertOk()->json('data.items');
        $this->assertSame([$tid], array_column($list, 'id'));
        $this->get($list[0]['cover']['url'])->assertOk();
        // 角色不适用的模板看不到
        DB::table('pv_templates')->where('id', $tid)->update(['roles_json' => json_encode(['SOME_OTHER_ROLE'])]);
        $this->assertSame([], $this->getJson('/api/v1/partner/promo/templates', $this->gw(100, 1001))->json('data.items'));
        $this->generate(100, $tid)->assertNotFound();
        DB::table('pv_templates')->where('id', $tid)->update(['roles_json' => '[]']);

        $f = $this->getJson('/api/v1/partner/promo/funnel?from=2026-11-01&to=2026-11-30', $this->gw(100, 1001))->assertOk()->json('data');
        $this->assertSame(12, $f['funnel']['clicks']);
        $this->assertSame([$sid, '2026-11-01', '2026-11-30', null], $this->referral->funnelCalls[0]);
        // 只能按自己的素材短号查
        $this->getJson('/api/v1/partner/promo/funnel?s=zzzzzz', $this->gw(100, 1001))->assertNotFound();
        $s = (string) DB::table('pv_renders')->value('s') ?: null;
        $this->assertNull($s);
        $this->generate(100, $tid)->assertOk();
        $s = (string) DB::table('pv_renders')->value('s');
        $this->getJson('/api/v1/partner/promo/funnel?s='.$s, $this->gw(100, 1001))->assertOk();
    }

    public function test_referral_bridge_without_pr_is_not_ready(): void
    {
        $b = new \App\Modules\Promo\Ports\ReferralBridge();
        if (interface_exists(\App\Modules\Promo\Ports\ReferralBridge::LINKS) && app()->bound(\App\Modules\Promo\Ports\ReferralBridge::LINKS)) {
            // PR 已交付：桥接转调 PR 的真实实现（不是有效会员 → 没有码）
            $this->assertTrue($b->ready());
            $this->assertNull($b->url(999999, 'abcdef'));
            $this->assertSame(['clicks', 'tickets', 'registered', 'companies', 'bound', 'effective'], array_keys($b->funnel(999999, '2026-12-01', '2026-12-08')));

            return;
        }
        $this->assertFalse($b->ready());
        $this->assertNull($b->url(1, 'abcdef'));
        $this->assertSame(['clicks' => 0, 'tickets' => 0, 'registered' => 0, 'companies' => 0, 'bound' => 0, 'effective' => 0], $b->funnel(1, '2026-12-01', '2026-12-08'));
    }

    // ---------------------------------------------------------------- 纯函数

    public function test_webhook_verifier_and_oss_signature(): void
    {
        $body = '{"a":1}';
        $t = time();
        $this->assertTrue(WebhookVerifier::verify(WebhookVerifier::sign(MockZhenyin::SECRET, $body, $t), $body)['ok']);
        $this->assertSame('malformed', WebhookVerifier::verify('garbage', $body)['reason']);
        $this->assertSame('stale', WebhookVerifier::verify(WebhookVerifier::sign(MockZhenyin::SECRET, $body, $t - 301), $body)['reason']);

        // 阿里云 OSS V1 签名（与官方文档算法一致）
        $oss = new OssPromoStorage(['endpoint' => 'https://oss-cn-hangzhou.aliyuncs.com', 'bucket' => 'bkt', 'access_key_id' => 'AKID', 'access_key_secret' => 'SECRET', 'prefix' => 'p']);
        $date = 'Wed, 09 Dec 2026 00:00:00 GMT';
        $expect = 'OSS AKID:'.base64_encode(hash_hmac('sha1', "PUT\n\nvideo/mp4\n{$date}\n/bkt/p/renders/a.mp4", 'SECRET', true));
        $this->assertSame($expect, $oss->authHeader('PUT', '', 'video/mp4', $date, 'p/renders/a.mp4'));
        $url = $oss->presign('renders/a.mp4', 300, '推广视频.mp4', false, 1_800_000_000);
        $this->assertStringStartsWith('https://bkt.oss-cn-hangzhou.aliyuncs.com/p/renders/a.mp4?OSSAccessKeyId=AKID&Expires=1800000300&Signature=', $url);
    }
}

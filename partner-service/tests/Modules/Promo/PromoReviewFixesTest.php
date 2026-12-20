<?php

namespace Tests\Modules\Promo;

use App\Modules\Promo\Renders\RenderService;
use App\Modules\Promo\Storage\PromoStorage;
use Illuminate\Support\Facades\DB;

/**
 * RP 复核修复的回归用例（product/promo-handoff/RP-review.md R-07 ~ R-10）。
 */
class PromoReviewFixesTest extends PromoTestCase
{
    /** R-07：两次拉回同一条（回调 + 轮询）各用各的存储键；输的一方删不到赢家的文件 */
    public function test_each_fetch_uses_its_own_storage_key(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $zyId = (string) DB::table('pv_renders')->where('id', $rid)->value('zy_render_id');
        $this->zy->complete($zyId);
        $this->deliver($zyId)->assertOk();
        $this->app->terminate();
        if (DB::table('pv_renders')->where('id', $rid)->value('status') !== 'ready') {
            $this->artisan('promo:run poll')->assertSuccessful();
        }
        $k1 = (string) DB::table('pv_renders')->where('id', $rid)->value('storage_key');
        $this->assertMatchesRegularExpression('#-[0-9a-f]{8}\.mp4$#', $k1);
        // 模拟另一个并发拉回：行又回到 fetching 再拉一次，新键与旧键不同，旧文件仍在
        DB::table('pv_renders')->where('id', $rid)->update(['status' => 'fetching']);
        $this->assertTrue(app(RenderService::class)->fetch($rid));
        $k2 = (string) DB::table('pv_renders')->where('id', $rid)->value('storage_key');
        $this->assertNotSame($k1, $k2);
        $this->assertTrue(app(PromoStorage::class)->exists($k1));
        $this->assertTrue(app(PromoStorage::class)->exists($k2));
    }

    /** R-09：成片地址不是帧印同源签名链接 = 永久错误，直接失败，不再占着「生成中」 */
    public function test_bad_output_url_fails_render_instead_of_sticking_in_fetching(): void
    {
        $tid = $this->listedTemplate();
        $this->partner(100);
        $rid = (int) $this->generate(100, $tid)->json('data.render.id');
        $zyId = (string) DB::table('pv_renders')->where('id', $rid)->value('zy_render_id');
        $this->zy->complete($zyId);
        $this->zy->renders[$zyId]['output']['url'] = 'http://169.254.169.254/files/x.mp4';
        $this->deliver($zyId)->assertOk();
        $this->app->terminate();
        $this->artisan('promo:run poll')->assertSuccessful();
        $row = DB::table('pv_renders')->find($rid);
        $this->assertSame('failed', $row->status);
        $this->assertSame('fetch_failed', $row->error_code);
    }

    /** R-08：用真实服务商预览的成片不能拿来上架（会成为所有伙伴看到的封面） */
    public function test_preview_with_real_partner_cannot_be_listed(): void
    {
        $tid = $this->listedTemplate();
        $sid = $this->partner(100);
        $this->postJson("/api/v1/partner/admin/promo/templates/{$tid}/unlist", [], $this->admin())->assertOk();
        $before = (string) DB::table('pv_templates')->where('id', $tid)->value('preview_key');
        $this->postJson("/api/v1/partner/admin/promo/templates/{$tid}/preview", ['subject_id' => $sid], $this->admin())->assertOk();
        $this->deliver($this->zy->complete($this->zy->lastRenderId())['id'])->assertOk();
        $after = (string) DB::table('pv_templates')->where('id', $tid)->value('preview_key');
        $this->assertNotSame($before, $after, '每次预览独立存储键，不覆盖之前的封面');
        $this->postJson("/api/v1/partner/admin/promo/templates/{$tid}/list", [], $this->admin())->assertStatus(409);
        // 再用样例服务商预览一次就能上架
        $this->postJson("/api/v1/partner/admin/promo/templates/{$tid}/preview", [], $this->admin())->assertOk();
        $this->deliver($this->zy->complete($this->zy->lastRenderId())['id'])->assertOk();
        $this->postJson("/api/v1/partner/admin/promo/templates/{$tid}/list", [], $this->admin())->assertOk();
    }
}

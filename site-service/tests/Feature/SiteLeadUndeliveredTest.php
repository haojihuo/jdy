<?php

namespace Tests\Feature;

use App\Site\Models\Site;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** G4（2026-12-19）：官网留言不再静默丢失 —— 表单拒收回 424、内容加密留存、概览「没送达的留言」能看能重投；填错不占限流 */
class SiteLeadUndeliveredTest extends TestCase
{
    use SiteCoreSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform($this->rows(2));
    }

    private function liveKey(int $company = 101): string
    {
        [, $config] = $this->openSite($company);
        $this->saveConfig($this->richConfig($config), $company)->assertOk();
        $this->publish($company)->assertStatus(201);

        return (string) Site::query()->where('company_id', $company)->value('public_key');
    }

    public function test_rejected_lead_is_reported_kept_listed_and_retried(): void
    {
        $key = $this->liveKey();
        $this->fp['formsReject'] = true;
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['name' => '张三', 'phone' => '13800000000', 'message' => '要报价']], ['REMOTE_ADDR' => '10.1.0.1'])
            ->assertStatus(424)->assertJsonPath('code', 'SITE_LEAD_NOT_DELIVERED');
        $row = DB::table('site_leads_log')->where('status', 'failed')->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->payload_enc);
        $this->assertStringNotContainsString('13800000000', (string) $row->payload_enc);

        // 概览卡片：能看到内容和原因
        $list = $this->getJson('/api/v1/website/leads/undelivered', $this->gatewayHeaders())->assertOk();
        $list->assertJsonPath('data.failed', 1)->assertJsonPath('data.items.0.status', 'failed');
        $fields = collect($list->json('data.items.0.fields'))->pluck('value', 'label')->all();
        $this->assertSame('张三', $fields['姓名'] ?? null);
        $this->assertSame('13800000000', $fields['电话'] ?? null);
        // 普通成员看不到；别的企业看不到
        $this->getJson('/api/v1/website/leads/undelivered', $this->gatewayHeaders(101, 250))->assertStatus(403);
        $this->liveKey(102);
        $this->getJson('/api/v1/website/leads/undelivered', $this->gatewayHeaders(102))->assertOk()->assertJsonPath('data.failed', 0);
        $this->postJson("/api/v1/website/leads/{$row->id}/retry", [], $this->gatewayHeaders(102))->assertStatus(404);

        // 表单修好后手动重投：写进表单、清空加密内容
        $this->fp['formsReject'] = false;
        $this->postJson("/api/v1/website/leads/{$row->id}/retry", [], $this->gatewayHeaders())->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertCount(1, $this->formWrites);
        $after = DB::table('site_leads_log')->where('id', $row->id)->first();
        $this->assertSame('ok', $after->status);
        $this->assertNull($after->payload_enc);
        $this->getJson('/api/v1/website/leads/undelivered', $this->gatewayHeaders())->assertJsonPath('data.failed', 0);
    }

    public function test_dismiss_clears_content(): void
    {
        $key = $this->liveKey();
        $this->fp['formsReject'] = true;
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['phone' => '13800000001']])->assertStatus(424);
        $id = (int) DB::table('site_leads_log')->value('id');
        $this->postJson("/api/v1/website/leads/{$id}/dismiss", [], $this->gatewayHeaders())->assertOk();
        $this->assertNull(DB::table('site_leads_log')->where('id', $id)->value('payload_enc'));
        $this->postJson("/api/v1/website/leads/{$id}/retry", [], $this->gatewayHeaders())->assertStatus(404);
    }

    public function test_field_errors_point_at_fields_and_do_not_use_rate_limit(): void
    {
        $key = $this->liveKey();
        $url = "/site-api/v1/s/{$key}/leads";
        for ($i = 0; $i < 3; $i++) {
            $this->postJson($url, ['fields' => ['phone' => 'abc']], ['REMOTE_ADDR' => '10.1.0.9'])
                ->assertStatus(422)->assertJsonPath('data.errors.0.path', 'fields.phone');
        }
        // 改对以后照常能交（填错的不计入每分钟 3 次）
        $this->postJson($url, ['fields' => ['phone' => '13800000002']], ['REMOTE_ADDR' => '10.1.0.9'])->assertOk()->assertJsonPath('data.status', 'ok');
    }

    public function test_optional_fields_left_empty_still_submit(): void
    {
        $key = $this->liveKey();
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['name' => '李四', 'phone' => '13800000003', 'message' => '', 'need' => '  ']])
            ->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertEquals(['f_name' => '李四', 'f_phone' => '13800000003', 'f_src' => '官网'], (array) $this->formWrites[0]['body']['root_values']);
    }

    public function test_blank_optional_field_required_by_form_gets_placeholder(): void
    {
        $key = $this->liveKey();
        $this->fp['formsRequire'] = 'f_msg';   // 表单把「留言」设成必填，访客没填
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['name' => '王五', 'phone' => '13800000005', 'message' => '']])
            ->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertCount(1, $this->formWrites);
        $this->assertSame('（访客未填写）', ((array) $this->formWrites[0]['body']['root_values'])['f_msg'] ?? null);
        $this->assertSame('王五', ((array) $this->formWrites[0]['body']['root_values'])['f_name'] ?? null);
    }

    public function test_unmapped_fields_are_merged_into_message_not_dropped(): void
    {
        $key = $this->liveKey();
        $this->postJson("/site-api/v1/s/{$key}/leads", ['fields' => ['phone' => '13800000006', 'company' => 'ACME', 'message' => '要报价']])->assertOk();
        $rv = (array) $this->formWrites[0]['body']['root_values'];
        $this->assertSame("要报价\n公司名称：ACME", $rv['f_msg'] ?? null);
    }

    public function test_browser_form_with_empty_optional_fields_submits(): void
    {
        $key = $this->liveKey();
        // 浏览器 FormData：没填的项是空串，框架会转成 null —— 以前报「格式不对」422
        $this->post("/site-api/v1/s/{$key}/leads", ['fields' => ['name' => '赵六', 'phone' => '13800000007', 'company' => '', 'need' => '', 'message' => ''], 'hp' => '', 't' => 10], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'ok');
    }

    public function test_plain_post_failure_shows_page_not_json(): void
    {
        $key = $this->liveKey();
        $this->fp['formsReject'] = true;
        $this->post("/site-api/v1/s/{$key}/leads", ['fields' => ['phone' => '13800000004']])
            ->assertStatus(424)->assertSee('提交没成功');
    }
}

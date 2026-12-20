<?php

namespace Tests\Feature;

use App\Models\WebOfficeToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * weboffice 接 billing-service（契约 §3 / §5 / D11）：f_weboffice、打开次数（预留 → 签 token → 提交）、
 * 同时编辑槽位（409 原样）、存储（402 原样）、幂等键、billing 不可用放行并补交、不受限企业本地放行、存量上报。
 */
class BillingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const DOCX = "PK\x03\x04fake-docx-bytes-v1";

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        $this->billing = BillingFake::install();
        $this->billing->company(7, [
            'wps_sessions' => ['type' => 'FLOW', 'limit' => 200, 'used' => 0],
            'wps_concurrency' => ['type' => 'RATE', 'limit' => 1, 'used' => 0],
        ], ['f_weboffice' => 1]);
    }

    private function register(bool $editable = true, int $user = 42): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('周报.docx', self::DOCX);

        return $this->call('POST', '/api/v1/weboffice/documents', ['editable' => $editable ? '1' : '0'], [], ['file' => $file],
            $this->transformHeadersToServerVars(['X-Company-Id' => '7', 'X-User-Id' => (string) $user, 'Accept' => 'application/json']));
    }

    public function test_open_reserves_and_commits_one_session_and_takes_an_edit_slot(): void
    {
        $doc = $this->register()->assertCreated()->json('data');

        $this->assertCount(1, $this->billing->calls('/reserve'));
        $this->assertCount(1, $this->billing->commits);
        $key = array_key_first($this->billing->commits);
        $this->assertStringStartsWith('weboffice-service:open:'.$doc['file_id'].':42:', $key);
        $this->assertSame('r1', $this->billing->commits[$key]['reservation_id']);
        $this->assertSame(['weboffice-service:wps:'.$doc['file_id'].':42'], $this->billing->slots['7:wps_concurrency']);
    }

    public function test_edit_slot_has_short_ttl_and_is_renewed_by_wps_callbacks(): void
    {
        $doc = $this->register()->assertCreated()->json('data');
        $acquire = $this->billing->calls('/concurrency/acquire');
        $this->assertCount(1, $acquire);
        $this->assertSame(600, $acquire[0]['body']['ttl_seconds']);

        $token = WebOfficeToken::query()->firstOrFail();
        $wo = app(\App\WebOffice\Billing\WebOfficeBilling::class);
        $wo->renewEdit($token);
        $wo->renewEdit($token); // 一分钟内只续一次
        $acquire = $this->billing->calls('/concurrency/acquire');
        $this->assertCount(2, $acquire);
        $this->assertSame('weboffice-service:wps:'.$doc['file_id'].':42', $acquire[1]['body']['slot_key']);
        $this->assertSame(['weboffice-service:wps:'.$doc['file_id'].':42'], $this->billing->slots['7:wps_concurrency']);

        // 只读 token 不续
        $token->can_edit = false;
        Cache::flush();
        $wo->renewEdit($token);
        $this->assertCount(2, $this->billing->calls('/concurrency/acquire'));
    }

    public function test_concurrency_409_and_quota_402_pass_through_unchanged(): void
    {
        config(['weboffice.access_mode' => 'log']); // 这里只测额度和限流，用同企业共用文档最省事；谁能看见 DocumentAccessTest
        $doc = $this->register()->assertCreated()->json('data');

        // 另一个人要编辑同一份：同时编辑上限 1，409 原样；没签出 token
        $r = $this->postJson("/api/v1/weboffice/documents/{$doc['file_id']}/token", ['editable' => true], ['X-Company-Id' => '7', 'X-User-Id' => '43']);
        $r->assertStatus(409);
        $this->assertSame(['code' => 'CONCURRENCY_LIMIT', 'message' => '并发上限', 'data' => ['meter' => 'wps_concurrency', 'limit' => 1]], $r->json());
        $this->assertSame(1, WebOfficeToken::query()->count());

        // 打开次数用完：402 原样，刚占的槽位还回去
        Cache::flush();
        $this->billing->company(7, ['wps_sessions' => ['type' => 'FLOW', 'limit' => 1, 'used' => 1], 'wps_concurrency' => ['type' => 'RATE', 'limit' => 5, 'used' => 0]]);
        $r = $this->postJson("/api/v1/weboffice/documents/{$doc['file_id']}/token", ['editable' => true], ['X-Company-Id' => '7', 'X-User-Id' => '44']);
        $r->assertStatus(402);
        $this->assertSame('QUOTA_EXCEEDED', $r->json('code'));
        $this->assertSame('wps_sessions', $r->json('data.meter'));
        $this->assertNotContains('weboffice-service:wps:'.$doc['file_id'].':44', $this->billing->slots['7:wps_concurrency']);
    }

    public function test_feature_off_and_storage_full(): void
    {
        $this->billing->company(7, [], ['f_weboffice' => 0]);
        $r = $this->register();
        $r->assertStatus(403);
        $this->assertSame(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '功能没开', 'data' => ['feature' => 'f_weboffice', 'name' => 'f_weboffice', 'upgrade_to' => 'PRO']], $r->json());
        $this->getJson('/api/v1/weboffice/documents', ['X-Company-Id' => '7', 'X-User-Id' => '42'])->assertOk();

        Cache::flush();
        $this->billing->company(7, ['storage_mb' => ['type' => 'STOCK', 'limit' => 1, 'used' => 1]], ['f_weboffice' => 1]);
        $this->register()->assertStatus(402)->assertJsonPath('data.meter', 'storage_mb');
    }

    public function test_billing_down_lets_opens_through_and_queues_usage(): void
    {
        $this->billing->down = true;
        $this->register()->assertCreated();

        $this->assertSame(1, DB::table('billing_pending_commits')->count());
        $key = DB::table('billing_pending_commits')->value('idempotency_key');
        $this->billing->down = false;
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $this->assertSame(0, DB::table('billing_pending_commits')->count());
        $this->assertArrayHasKey($key, $this->billing->commits);
    }

    public function test_exempt_company_short_circuits(): void
    {
        $this->billing->company(7, ['wps_sessions' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0]], ['f_weboffice' => 0], ['exempt' => true]);
        $this->register()->assertCreated();

        // 只问了一次快照，然后照常上报用量（不受限企业也记用量，给报表用），没有预留、没有占槽位
        $this->assertSame(['/entitlements', '/commit'], array_values(array_unique(array_column($this->billing->requests, 'path'))));
    }

    public function test_stock_report(): void
    {
        $this->register()->assertCreated();
        $this->artisan('billing:stock-report')->assertSuccessful();

        $this->assertSame('storage_mb', $this->billing->stock[0]['meter']);
        $this->assertSame(7, $this->billing->stock[0]['company']);
        // 不足 0.01 MB 的按 0.01 报（向上取整到 2 位小数）
        $this->assertEquals(0.01, $this->billing->stock[0]['value']);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\BillingFake;
use Tests\TestCase;

/**
 * survey 接 billing-service（契约 §3 / §5 / D11）：f_survey、问卷数、答卷「超了仍收只标记」、附件存储、
 * 拒绝原样透传、幂等键、billing 不可用放行并补交、不受限企业本地放行、存量上报。
 */
class BillingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER = ['X-Company-Id' => '2', 'X-User-Id' => '11', 'X-User-Name' => 'm'];

    private BillingFake $billing;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        $this->billing = BillingFake::install();
        // R1：问卷管理要管理员勾「问卷管理」（员工不能再管问卷）
        Http::fake(fn () => Http::response(['permission_level' => 'admin', 'perm_keys' => ['survey']]));
    }

    private function create(): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(self::MEMBER)->postJson('/api/v1/survey/surveys', ['schema' => [
            'title' => 't',
            'questions' => [
                ['id' => 'q1', 'type' => 'text', 'title' => '说点什么', 'required' => false],
                ['id' => 'q7', 'type' => 'file', 'title' => '附件', 'required' => false, 'props' => ['maxCount' => 2, 'accept' => 'image']],
            ],
        ]]);
    }

    private function published(): Survey
    {
        $id = $this->create()->assertCreated()->json('data.id');
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$id}/publish")->assertOk();

        return Survey::query()->findOrFail($id);
    }

    public function test_survey_count_limit_is_402_unchanged(): void
    {
        $this->billing->company(2, ['max_surveys' => ['type' => 'STOCK', 'limit' => 1, 'used' => 0]]);
        $this->create()->assertCreated();

        $r = $this->create();
        $r->assertStatus(402);
        $this->assertEquals($this->billing->quotaBody('max_surveys', 1, 1, 1), $r->json());
        $this->assertSame(1, Survey::query()->count());
    }

    public function test_feature_off_blocks_admin_writes_only(): void
    {
        $survey = $this->published();
        Cache::flush();
        $this->billing->company(2, [], ['f_survey' => 0]);

        $r = $this->create();
        $r->assertStatus(403);
        $this->assertSame(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '功能没开', 'data' => ['feature' => 'f_survey', 'name' => 'f_survey', 'upgrade_to' => 'PRO']], $r->json());
        // 读和填写照常
        $this->withHeaders(self::MEMBER)->getJson('/api/v1/survey/surveys')->assertOk();
        $this->postJson("/api/v1/survey-public/{$survey->code}/responses", ['answers' => ['q1' => 'x']])->assertCreated();
    }

    public function test_responses_are_committed_once_and_over_quota_ones_are_kept_and_marked(): void
    {
        $this->billing->company(2, ['survey_responses' => ['type' => 'FLOW', 'limit' => 1, 'used' => 0]]);
        $survey = $this->published();

        $first = $this->postJson("/api/v1/survey-public/{$survey->code}/responses", ['answers' => ['q1' => 'a']])->assertCreated()->json('data.id');
        $this->assertArrayHasKey('survey-service:response:'.$first, $this->billing->commits);
        $this->assertFalse((bool) SurveyResponse::query()->find($first)->over_quota);

        // 本月已满：答卷照收，只打标记
        Cache::flush();
        $this->billing->company(2, ['survey_responses' => ['type' => 'FLOW', 'limit' => 1, 'used' => 1]]);
        $second = $this->postJson("/api/v1/survey-public/{$survey->code}/responses", ['answers' => ['q1' => 'b']])->assertCreated()->json('data.id');
        $this->assertTrue((bool) SurveyResponse::query()->find($second)->over_quota);
        $this->assertSame(2, SurveyResponse::query()->count());
    }

    public function test_billing_down_lets_everything_through_and_queues_usage(): void
    {
        $this->billing->down = true;
        $survey = $this->published();
        $id = $this->postJson("/api/v1/survey-public/{$survey->code}/responses", ['answers' => ['q1' => 'a']])->assertCreated()->json('data.id');
        $this->post("/api/v1/survey-public/{$survey->code}/files", ['question_id' => 'q7', 'file' => UploadedFile::fake()->image('a.png', 10, 10)])->assertCreated();

        $this->assertSame('survey-service:response:'.$id, DB::table('billing_pending_commits')->value('idempotency_key'));
        $this->billing->down = false;
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $this->artisan('billing:flush-pending')->assertSuccessful();
        $this->assertSame(0, DB::table('billing_pending_commits')->count());
        $this->assertCount(1, $this->billing->commits);
    }

    public function test_storage_limit_blocks_uploads(): void
    {
        $this->billing->company(2, ['storage_mb' => ['type' => 'STOCK', 'limit' => 1, 'used' => 1]]);
        $survey = $this->published();

        $r = $this->post("/api/v1/survey-public/{$survey->code}/files", ['question_id' => 'q7', 'file' => UploadedFile::fake()->image('a.png', 10, 10)], ['Accept' => 'application/json']);
        $r->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.meter', 'storage_mb');
    }

    public function test_exempt_company_short_circuits(): void
    {
        $this->billing->company(2, ['max_surveys' => ['type' => 'STOCK', 'limit' => 0, 'used' => 0]], ['f_survey' => 0], ['exempt' => true]);
        $this->create()->assertCreated();
        $this->create()->assertCreated();

        $this->assertSame(['/entitlements'], array_values(array_unique(array_column($this->billing->requests, 'path'))));
    }

    public function test_stock_report(): void
    {
        $this->published();
        DB::table('survey_files')->insert(['file_id' => 'f1', 'survey_id' => 1, 'company_id' => 2, 'question_id' => 'q7', 'path' => 'x', 'name' => 'a', 'size' => 3145728, 'mime' => 'image/png', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('billing:stock-report')->assertSuccessful();

        $byMeter = array_column($this->billing->stock, 'value', 'meter');
        $this->assertEquals(1, $byMeter['max_surveys']);
        $this->assertEquals(3, $byMeter['storage_mb']);
    }
}

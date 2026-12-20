<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** W3 客户统计（product/22 W3）：survey-service 的 internal/survey/customer-stats 两个只读口 */
class CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Customer-Stats-Token' => 'cs-stats-token'];

    private const URL = '/api/v1/internal/survey/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_stats.token' => 'cs-stats-token', 'survey.internal_service_token' => 'svc-token']);
    }

    private function survey(int $cid, string $code, string $status, bool $deleted = false): int
    {
        $now = Carbon::now();

        return DB::table('surveys')->insertGetId(['company_id' => $cid, 'code' => $code, 'title' => '满意度'.$code, 'status' => $status,
            'schema' => json_encode(['questions' => [['title' => '机密题目']]]), 'settings' => json_encode(['password' => 'p@ss']),
            'owner_id' => 3, 'owner_name' => '张机密', 'response_count' => 2, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $deleted ? $now : null]);
    }

    private function response(int $cid, int $sid, Carbon $at): void
    {
        DB::table('survey_responses')->insert(['survey_id' => $sid, 'company_id' => $cid, 'version' => 1,
            'answers' => json_encode(['q1' => '机密答案 13800138000']), 'user_name' => '李机密', 'ip' => '10.9.8.7',
            'submitted_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_token_is_always_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory', ['X-Company-Id' => '1', 'X-User-Id' => '1'])->assertStatus(403);
        // X3 / E4：本服务原有的内部口令（网关会自动附带）即使正确也不再放行
        $this->getJson(self::URL.'?company_ids=1', ['X-Internal-Service-Token' => 'svc-token'])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Internal-Service-Token' => 'svc-token', 'X-Customer-Stats-Token' => 'nope'])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', self::H)->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::URL, self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=-1', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), self::H)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), self::H)->assertOk()->assertJsonCount(200, 'data.companies');
    }

    public function test_empty_and_counts(): void
    {
        $this->getJson(self::URL.'?company_ids=4', self::H)->assertOk()->assertJsonPath('data.service', 'survey')
            ->assertJsonPath('data.companies.4.surveys', 0)->assertJsonPath('data.companies.4.responses', 0)->assertJsonPath('data.companies.4.last_response_at', null);

        $a = $this->survey(4, 'A1', 'published');
        $this->survey(4, 'A2', 'draft');
        $this->survey(4, 'A3', 'ended', true);
        $b = $this->survey(5, 'B1', 'published');
        $this->response(4, $a, Carbon::now());
        $this->response(4, $a, Carbon::now()->subDays(45));
        $this->response(5, $b, Carbon::now());
        DB::table('survey_templates')->insert(['company_id' => 4, 'name' => 'T', 'schema' => '{}', 'settings' => '{}', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        DB::table('survey_templates')->insert(['company_id' => 0, 'key' => 'builtin', 'name' => '内置', 'schema' => '{}', 'settings' => '{}', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        DB::table('survey_files')->insert(['file_id' => 'f1', 'survey_id' => $a, 'company_id' => 4, 'question_id' => 'q2', 'path' => 'x/机密.pdf', 'name' => '机密.pdf', 'size' => 3145728, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

        $r = $this->getJson(self::URL.'?company_ids=4,5', self::H)->assertOk();
        $i = $r->json('data.companies.4');
        $this->assertSame(2, $i['surveys'], '软删的不算');
        $this->assertSame(1, $i['surveys_published']);
        $this->assertSame(['draft' => 1, 'published' => 1], $i['surveys_by_status']);
        $this->assertSame(2, $i['responses']);
        $this->assertSame(1, $i['responses_30d']);
        $this->assertNotNull($i['last_response_at']);
        $this->assertSame(1, $i['templates'], '内置模板不算');
        $this->assertSame(1, $i['files']);
        $this->assertEqualsWithDelta(3.0, $i['files_mb'], 0.001);
        $this->assertSame(1, $r->json('data.companies.5.responses'));
        $this->assertStringEndsWith('+08:00', $i['last_response_at']);
    }

    public function test_inventory_has_no_content_or_personal_data(): void
    {
        $a = $this->survey(4, 'ZXCV12', 'published');
        $this->survey(4, 'GONE01', 'draft', true);
        $this->response(4, $a, Carbon::now());
        $r = $this->getJson(self::URL.'/4/inventory', self::H)->assertOk()
            ->assertJsonCount(1, 'data.surveys')->assertJsonPath('data.surveys.0.title', '满意度ZXCV12')
            ->assertJsonPath('data.surveys.0.responses_30d', 1)->assertJsonPath('data.surveys_truncated', false)
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.responses', 1)->assertJsonPath('data.summary.surveys', 1);
        $body = $r->getContent();
        foreach (['机密', '13800138000', '10.9.8.7', 'p@ss', '"code":"ZXCV12"', '张机密'] as $no) {
            $this->assertStringNotContainsString($no, $body);
        }
        $this->getJson(self::URL.'/77/inventory', self::H)->assertOk()->assertJsonCount(0, 'data.surveys');
    }
}

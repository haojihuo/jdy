<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** W3 客户统计（product/22 W3）：page-service 的 page-internal/customer-stats 三个只读口 */
class CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Customer-Stats-Token' => 'cs-stats-token'];

    private const URL = '/api/v1/internal/page/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_stats.token' => 'cs-stats-token', 'jdy2_internal.internal_service_token' => 'svc-token', 'assistant.page_internal_ai_token' => 'page-ai-token']);
    }

    private function page(int $cid, int $column, string $status, ?Carbon $publishedAt = null): int
    {
        $now = Carbon::now();

        return DB::table('pg_pages')->insertGetId(['company_id' => $cid, 'system_id' => 1, 'column_id' => $column, 'name' => '页面'.$column,
            'status' => $status, 'published_at' => $publishedAt, 'created_by' => 1, 'updated_by' => 2, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function version(int $cid, int $pageId, int $no, string $source = '<template>机密源码</template>'): int
    {
        return DB::table('pg_versions')->insertGetId(['company_id' => $cid, 'page_id' => $pageId, 'version_no' => $no,
            'manifest' => json_encode(['sources' => [['form' => 'f1'], ['form' => 'f2']], 'title' => '机密标题', 'api_secret' => 'x']),
            'resolved' => json_encode(['机密' => 1]), 'source' => $source, 'source_digest' => hash('sha256', $source),
            'build_status' => 'ok', 'build_errors' => json_encode([]), 'bundle_key' => 'secret-bundle-key-abc'.$pageId.'-'.$no, 'bundle_bytes' => 1234,
            'created_by' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    public function test_token_is_always_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'nope'])->assertStatus(403);
        // ai 专用那把（page-internal）不认
        $this->getJson(self::URL.'?company_ids=1', ['X-Ai-Internal-Token' => 'page-ai-token'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory')->assertStatus(403);
        $this->getJson(self::URL.'/1/pages/1')->assertStatus(403);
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
        $this->getJson(self::URL.'?company_ids=0', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), self::H)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), self::H)->assertOk()->assertJsonCount(200, 'data.companies');
    }

    public function test_empty_and_counts(): void
    {
        $this->getJson(self::URL.'?company_ids=5', self::H)->assertOk()->assertJsonPath('data.service', 'page')
            ->assertJsonPath('data.companies.5.pages', 0)->assertJsonPath('data.companies.5.versions', 0)->assertJsonPath('data.companies.5.last_updated_at', null);

        $a = $this->page(5, 10, 'published', Carbon::now());
        $this->page(5, 11, 'draft');
        $this->page(6, 10, 'draft');
        $this->version(5, $a, 1);
        $this->version(5, $a, 2);
        $r = $this->getJson(self::URL.'?company_ids=5,6', self::H)->assertOk();
        $this->assertSame(2, $r->json('data.companies.5.pages'));
        $this->assertStringEndsWith('+08:00', $r->json('data.companies.5.last_published_at'));
        $this->assertSame(1, $r->json('data.companies.5.pages_published'));
        $this->assertSame(['draft' => 1, 'published' => 1], $r->json('data.companies.5.pages_by_status'));
        $this->assertSame(2, $r->json('data.companies.5.versions'));
        $this->assertNotNull($r->json('data.companies.5.last_published_at'));
        $this->assertSame(1, $r->json('data.companies.6.pages'));
        $this->assertSame(0, $r->json('data.companies.6.versions'));
    }

    public function test_inventory_and_definition_summary_hide_source(): void
    {
        $a = $this->page(5, 10, 'published', Carbon::now());
        $v1 = $this->version(5, $a, 1);
        $v2 = $this->version(5, $a, 2, 'abc');
        DB::table('pg_pages')->where('id', $a)->update(['current_version_id' => $v2, 'published_version_id' => $v1]);
        $other = $this->page(6, 10, 'draft');

        $inv = $this->getJson(self::URL.'/5/inventory', self::H)->assertOk()->assertJsonCount(1, 'data.pages')
            ->assertJsonPath('data.pages.0.versions', 2)->assertJsonPath('data.pages.0.latest_version_no', 2)->assertJsonPath('data.pages_truncated', false)
            ->assertJsonPath('data.pages.0.title', '页面10')->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.pages', 1)->assertJsonPath('data.summary.versions', 2);
        $this->assertStringNotContainsString('机密', $inv->getContent());

        $d = $this->getJson(self::URL."/5/pages/{$a}", self::H)->assertOk()
            ->assertJsonPath('data.kind', 'page')->assertJsonPath('data.id', (string) $a)->assertJsonPath('data.name', '页面10')
            ->assertJsonPath('data.definition.version', 2)->assertJsonPath('data.definition.source_digest', 'abc')
            ->assertJsonPath('data.definition.components_summary.0.type', 'source')
            ->assertJsonPath('data.definition.components_summary.0.count', 2)
            ->assertJsonCount(2, 'data.definition.versions')
            ->assertJsonPath('data.definition.versions.0.version_no', 2)->assertJsonPath('data.definition.versions.0.is_current', true)
            ->assertJsonPath('data.definition.versions.0.source_bytes', 3)
            ->assertJsonPath('data.definition.versions.1.is_published', true)
            ->assertJsonPath('data.definition.versions.1.manifest_summary.sources.count', 2);
        $body = $d->getContent();
        foreach (['机密', 'secret-bundle-key-abc', 'api_secret', '<template>'] as $no) {
            $this->assertStringNotContainsString($no, $body);
        }
        $this->getJson(self::URL."/5/pages/{$other}", self::H)->assertStatus(404);
        $this->getJson(self::URL.'/5/pages/999', self::H)->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');

        // 当前版本源码前 2000 字：去掉 URL 查询串和长 token
        $v3 = $this->version(5, $a, 3, '<div>"https://api.example.com/x?sign=abcdef&t=1" Bearer eyJhbGciOiJIUzI1NiJ9xyz token: s3cr3tvalue '.str_repeat('a', 40).'</div>'.str_repeat('<p>z</p>', 400));
        DB::table('pg_pages')->where('id', $a)->update(['current_version_id' => $v3]);
        $dig = (string) $this->getJson(self::URL."/5/pages/{$a}", self::H)->assertOk()->json('data.definition.source_digest');
        $this->assertLessThanOrEqual(2000, mb_strlen($dig));
        $this->assertGreaterThan(1000, mb_strlen($dig));
        foreach (['sign=abcdef', 'eyJhbGciOiJIUzI1NiJ9xyz', 's3cr3tvalue', str_repeat('a', 40)] as $no) {
            $this->assertStringNotContainsString($no, $dig);
        }
        $this->assertStringContainsString('https://api.example.com/x', $dig);
    }
}

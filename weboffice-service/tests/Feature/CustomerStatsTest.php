<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** W3 客户统计（product/22 W3）：weboffice-service 的 internal/weboffice/customer-stats 两个只读口 */
class CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Customer-Stats-Token' => 'cs-stats-token'];

    private const URL = '/api/v1/internal/weboffice/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_stats.token' => 'cs-stats-token', 'weboffice.gateway_token' => 'gw-token', 'weboffice.gateway_token_enforce' => false]);
    }

    private function doc(int $cid, string $fileId, string $type, int $size, int $versions): void
    {
        $now = Carbon::now();
        DB::table('weboffice_files')->insert(['file_id' => $fileId, 'company_id' => $cid, 'dedupe_key' => 'ai-report:'.$fileId, 'name' => $fileId.'.docx',
            'office_type' => $type, 'source_type' => 'url', 'source' => json_encode(['url' => 'https://secret.example/机密']), 'version' => $versions, 'size' => $size,
            'sha1' => null, 'creator_id' => 1, 'modifier_id' => 2, 'created_at' => $now, 'updated_at' => $now]);
        for ($v = 1; $v <= $versions; $v++) {
            DB::table('weboffice_versions')->insert(['file_id' => $fileId, 'version' => $v, 'path' => 'disk/机密/'.$fileId.'/'.$v, 'size' => 1048576, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('weboffice_tokens')->insert(['token' => 'tok-'.$fileId, 'file_id' => $fileId, 'company_id' => $cid, 'user_id' => 1, 'expires_at' => $now->copy()->addHour(), 'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_token_is_always_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory')->assertStatus(403);
        // X3 / E4：本服务原有的内部口令（网关会自动附带）即使正确也不再放行
        $this->getJson(self::URL.'?company_ids=1', ['X-Gateway-Internal-Token' => 'gw-token'])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Gateway-Internal-Token' => 'gw-token', 'X-Customer-Stats-Token' => 'nope'])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', self::H)->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson(self::URL, self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=abc', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), self::H)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), self::H)->assertOk()->assertJsonCount(200, 'data.companies');
    }

    public function test_empty_and_counts(): void
    {
        $this->getJson(self::URL.'?company_ids=2', self::H)->assertOk()->assertJsonPath('data.service', 'weboffice')
            ->assertJsonPath('data.companies.2.documents', 0)->assertJsonPath('data.companies.2.versions', 0)->assertJsonPath('data.companies.2.last_updated_at', null);

        $this->doc(2, 'fa', 'w', 2097152, 2);
        $this->doc(2, 'fb', 's', 1048576, 1);
        $this->doc(3, 'fc', 'w', 7, 3);
        $r = $this->getJson(self::URL.'?company_ids=2,3', self::H)->assertOk();
        $i = $r->json('data.companies.2');
        $this->assertSame(2, $i['files']);
        $this->assertSame(2, $i['documents']);
        $this->assertSame(['s' => 1, 'w' => 1], $i['documents_by_type']);
        $this->assertSame(3, $i['versions']);
        $this->assertEqualsWithDelta(3.0, $i['current_mb'], 0.001);
        $this->assertEqualsWithDelta(3.0, $i['storage_mb'], 0.001);
        $this->assertSame(3, $r->json('data.companies.3.versions'));
    }

    public function test_inventory_has_no_paths_or_links(): void
    {
        $this->doc(2, 'fa', 'w', 1000, 2);
        $this->doc(3, 'fc', 'w', 7, 1);
        $r = $this->getJson(self::URL.'/2/inventory', self::H)->assertOk()
            ->assertJsonCount(1, 'data.documents')->assertJsonPath('data.documents.0.name', 'fa.docx')
            ->assertJsonPath('data.documents.0.versions', 2)->assertJsonPath('data.documents_truncated', false)
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.files', 1);
        foreach (['机密', 'secret.example', 'tok-fa', 'ai-report', 'disk/'] as $no) {
            $this->assertStringNotContainsString($no, $r->getContent());
        }
    }
}

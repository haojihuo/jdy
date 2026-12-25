<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 权益快照里报表、数据流、单据规则的已用数：缓存、响应后再问、问不到是「未知」 */
class LiveUsageTest extends TestCase
{
    private function snap(string $service = 'company-service', int $company = 501): array
    {
        config(['billing.internal_token' => 'tok', 'billing.live_usage_url' => 'http://inst.test']);
        $r = $this->withHeaders(['X-Billing-Internal-Token' => 'tok', 'X-Company-Id' => (string) $company, 'X-Service-Name' => $service])
            ->getJson('/api/v1/internal/billing/entitlements/'.$company)->assertOk();

        return array_map(fn ($k) => $r->json('data.meters.'.$k.'.used'), ['r' => 'max_reports', 'd' => 'data_factory_cards', 'g' => 'max_docgen_rules']);
    }

    private function answer(mixed $body, int $status = 200): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['inst.test/*' => is_callable($body) ? $body : Http::response(['code' => 'OK', 'data' => ['used' => $body]], $status)]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        app(\App\Billing\Catalog::class)->flush();
        Cache::flush();
    }

    public function test_page_gets_unknown_first_then_number_without_waiting(): void
    {
        $this->answer(['max_reports' => 1, 'data_factory_cards' => 2, 'max_docgen_rules' => 21]);
        $this->assertSame(['r' => null, 'd' => null, 'g' => null], $this->snap());   // 这次不等，响应后才问
        $this->assertSame(['r' => 1, 'd' => 2, 'g' => 21], $this->snap());
        $this->snap();
        $this->assertCount(1, Http::recorded(fn ($q) => str_contains($q->url(), 'inst.test'))); // 60 秒内不再问
    }

    public function test_ai_waits_once_and_gets_fresh_number(): void
    {
        $this->answer(['max_reports' => 1, 'data_factory_cards' => 0, 'max_docgen_rules' => 3]);
        $this->assertSame(['r' => 1, 'd' => 0, 'g' => 3], $this->snap('ai-service'));
        Http::assertSent(fn ($q) => $q->hasHeader('X-Company-Id', '501') && $q->hasHeader('X-Billing-Internal-Token', 'tok'));
    }

    public function test_failure_keeps_recent_number_then_unknown_never_zero(): void
    {
        $this->answer(['max_reports' => 1, 'data_factory_cards' => 2, 'max_docgen_rules' => 3]);
        $this->snap('ai-service');
        $this->answer(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->travel(5)->minutes();
        $this->assertSame(['r' => 1, 'd' => 2, 'g' => 3], $this->snap('ai-service'));
        $this->travel(6)->minutes();
        $this->assertSame(['r' => null, 'd' => null, 'g' => null], $this->snap('ai-service'));
        $this->answer([], 500);
        $this->travel(1)->minutes();
        $this->assertSame(['r' => null, 'd' => null, 'g' => null], $this->snap('ai-service'));
    }

    public function test_one_unknown_item_does_not_become_zero_and_backs_off(): void
    {
        $this->answer(['max_reports' => null, 'data_factory_cards' => 2, 'max_docgen_rules' => 3]);
        $this->assertSame(['r' => null, 'd' => 2, 'g' => 3], $this->snap('ai-service'));
        $this->snap('ai-service');
        $this->assertCount(1, Http::recorded(fn ($q) => str_contains($q->url(), 'inst.test'))); // 15 秒内不追着问
        $this->assertSame(2, DB::table('stock_report_values')->where('company_id', 501)->count());
    }
}

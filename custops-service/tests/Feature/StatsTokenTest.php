<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSources;
use Tests\TestCase;

/**
 * X3 / 契约 23 E4：custops 调各服务 customer-stats 只用独立统计口令 X-Customer-Stats-Token（CS_CUSTOMER_STATS_TOKEN），
 * 不再带各服务自己的内部口令（上游 7 个的全局守卫口令、ai 的分组口令除外）；统计口令没配 = 所有源都「未接入」，一个请求都不发。
 */
class StatsTokenTest extends TestCase
{
    public function test_every_source_call_carries_stats_token_and_no_foreign_tokens(): void
    {
        $f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->getJson('/api/v1/platform/customer-center/customers/12/tabs/build', $this->gw())->assertOk()->assertJsonPath('data.partial', false);
        $this->getJson('/api/v1/platform/customer-center/customers/12/tabs/ai', $this->gw())->assertOk()->assertJsonPath('data.sections.ai.status', 'ok');
        $this->assertNotEmpty($f->hits);

        $seen = 0;
        Http::assertSent(function (Request $r) use (&$seen) {
            $host = (string) parse_url($r->url(), PHP_URL_HOST);
            $svc = substr($host, 0, -5);
            if (! in_array($svc, FakeSources::SERVICES, true)) {
                return true;
            }
            $seen++;
            $this->assertSame(['tok-stats'], $r->header('X-Customer-Stats-Token'), $svc);
            foreach (['X-Billing-Internal-Token', 'X-Partner-Internal-Token', 'X-Market-Internal-Token', 'X-Installer-Internal-Token', 'X-Docgen-Internal-Token', 'X-Gateway-Internal-Token'] as $h) {
                $this->assertFalse($r->hasHeader($h), "$svc 不该带 $h");
            }
            $this->assertSame(in_array($svc, FakeSources::UPSTREAM, true), $r->hasHeader('X-Internal-Service-Token'), $svc);
            $this->assertSame($svc === 'ai', $r->hasHeader('X-Ai-Internal-Token'), $svc);

            return true;
        });
        $this->assertGreaterThan(10, $seen);
    }

    public function test_without_stats_token_all_sources_are_not_configured(): void
    {
        config(['custops.stats_token' => '']);
        $f = FakeSources::standard()->install();
        $this->artisan('custops:snapshot')->assertSuccessful();
        $this->assertSame([], array_values(array_filter($f->hits, fn ($h) => ! str_starts_with($h, 'company /api/v1/internal/customer-stats/companies'))),
            '只有名单接口之外一个都不调');
        $r = $this->getJson('/api/v1/platform/customer-center/sources', $this->gw())->assertOk();
        foreach ($r->json('data.sources') as $s) {
            $this->assertFalse($s['configured'], $s['service']);
        }
        $this->getJson('/api/v1/platform/customer-center/customers/12/tabs/build', $this->gw());
        $this->assertSame([], array_values(array_filter($f->hits, fn ($h) => ! str_contains($h, '/companies'))));
    }
}

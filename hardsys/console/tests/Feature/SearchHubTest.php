<?php

namespace Tests\Feature;

use App\Research\Search\KimiFetcher;
use App\Research\Search\SearchHub;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchHubTest extends TestCase
{
    public function test_merges_three_providers_and_counts_sources(): void
    {
        Http::fake([
            'api.bochaai.com/*' => Http::response(['data' => ['webPages' => ['value' => [
                ['name' => 'A 标准', 'url' => 'https://www.openstd.samr.gov.cn/a?utm_source=x', 'summary' => 'bocha summary'],
                ['name' => 'B', 'url' => 'https://example.com/b', 'snippet' => 'b'],
            ]]]]),
            'open.bigmodel.cn/*' => Http::response(['search_result' => [
                ['title' => 'A 标准', 'link' => 'https://openstd.samr.gov.cn/a/', 'content' => 'zhipu longer content here', 'media' => '国标委'],
            ]]),
            'api.moonshot.cn/v1/tools/search' => Http::response(['search_results' => [
                ['title' => 'A', 'url' => 'http://openstd.samr.gov.cn/a', 'snippet' => 'k'],
                ['title' => 'C', 'url' => 'https://example.org/c', 'snippet' => 'c'],
            ]]),
        ]);

        $r = app(SearchHub::class)->search('GB/T 33000', 5);

        $this->assertSame(['bocha' => 2, 'zhipu' => 1, 'kimi' => 2], $r['per_provider']);
        $this->assertCount(3, $r['results']);
        $top = $r['results'][0];
        $this->assertSame(['bocha', 'zhipu', 'kimi'], $top['sources'], '同一 URL 三家都搜到，排第一');
        $this->assertSame('zhipu longer content here', $top['snippet'], '保留最长摘要');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'moonshot') && $req['text_query'] === 'GB/T 33000');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'bigmodel') && $req['search_engine'] === 'search_pro');
    }

    public function test_one_provider_failing_does_not_break_others(): void
    {
        Http::fake([
            'api.bochaai.com/*' => Http::response('oops', 500),
            'open.bigmodel.cn/*' => Http::response(['search_result' => [['title' => 'x', 'link' => 'https://x.test/1', 'content' => '']]]),
            'api.moonshot.cn/*' => Http::response(['search_results' => []]),
        ]);
        $r = app(SearchHub::class)->search('q');
        $this->assertSame('http 500', $r['per_provider']['bocha']);
        $this->assertCount(1, $r['results']);
    }

    public function test_fetcher_blocks_internal_and_denied_hosts(): void
    {
        // 黑名单默认值里不再写死服务器地址（审计 Z-165）；要额外屏蔽的主机走 SEARCH_FETCH_DENY
        config(['search.fetch_denylist' => array_merge((array) config('search.fetch_denylist'), ['114.66.45.215'])]);
        $this->app->forgetInstance(KimiFetcher::class);
        $f = app(KimiFetcher::class);
        $this->assertFalse($f->allowed('http://127.0.0.1:9206/'));
        $this->assertFalse($f->allowed('http://10.0.0.5/'));
        $this->assertFalse($f->allowed('http://169.254.169.254/latest/meta-data'));
        $this->assertFalse($f->allowed('http://114.66.45.215:5174/'));
        $this->assertFalse($f->allowed('ftp://openstd.samr.gov.cn/x'));
        $this->assertTrue($f->allowed('https://openstd.samr.gov.cn/bzgk/gb/newGbInfo?hcno=1'));
        $this->assertTrue($f->allowed('https://sub.mem.gov.cn/'));
    }

    public function test_fetcher_allowlist_restricts_when_set(): void
    {
        $f = new KimiFetcher(['key' => 'k', 'fetch_url' => 'https://api.moonshot.cn/v1/tools/fetch'], ['localhost'], ['samr.gov.cn']);
        $this->assertTrue($f->allowed('https://openstd.samr.gov.cn/'));
        $this->assertFalse($f->allowed('https://example.com/'));
    }

    public function test_fetch_returns_markdown(): void
    {
        Http::fake(['api.moonshot.cn/v1/tools/fetch' => Http::response(['title' => 'T', 'markdown' => "# T\n\n正文"])]);
        $page = app(KimiFetcher::class)->fetch('https://openstd.samr.gov.cn/');
        $this->assertSame('T', $page['title']);
        $this->assertSame(mb_strlen("# T\n\n正文"), $page['length']);
    }
}

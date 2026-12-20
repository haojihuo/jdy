<?php

namespace Tests\Feature;

use App\Site\Content\PlatformClient;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FD7 线上发现：上游发布弹窗 / ai-service / 官网内容开通发布表单时都不传 definition_id，
 * 发布记录里 definition_id 为空 → 内容源与留言都读不到。有发布记录时要按栏目取最新定义。
 */
class SitePublishedDefinitionFallbackTest extends TestCase
{
    private function client(): PlatformClient
    {
        config(['site.company_url' => 'http://co.fd7', 'site.forms_url' => 'http://fm.fd7']);
        Cache::flush();

        return app(PlatformClient::class);
    }

    public function test_uses_definition_id_from_publish_record_when_present(): void
    {
        Http::fake(['co.fd7/*' => Http::response(['id' => 5, 'definition_id' => 77])]);
        $this->assertSame(77, $this->client()->publishedDefinitionId(2, 1, 9, 171));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'fm.fd7'));
    }

    public function test_falls_back_to_latest_definition_of_column(): void
    {
        Http::fake([
            'co.fd7/*' => Http::response(['id' => 5, 'definition_id' => null, 'scopes' => [['data_scope' => 'manage_own']]]),
            'fm.fd7/api/v1/forms/designer/definitions*' => Http::response(['definition' => ['id' => 121, 'system_id' => 9, 'column_id' => 171]]),
        ]);
        $this->assertSame(121, $this->client()->publishedDefinitionId(2, 1, 9, 171));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'fm.fd7/api/v1/forms/designer/definitions')
            && str_contains($r->url(), 'system_id=9') && str_contains($r->url(), 'column_id=171')
            && $r->header('X-Company-Id') === ['2'] && $r->header('X-System-Id') === ['9']);
    }

    public function test_unpublished_column_stays_null(): void
    {
        Http::fake([
            'co.fd7/*' => Http::response(['id' => null, 'definition_id' => null, 'scopes' => []]),
            'fm.fd7/*' => Http::response(['definition' => ['id' => 121]]),
        ]);
        $this->assertNull($this->client()->publishedDefinitionId(2, 1, 9, 171));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'fm.fd7'));
    }

    public function test_publish_lookup_denied_is_null(): void
    {
        Http::fake(['co.fd7/*' => Http::response(['message' => 'no'], 403)]);
        $this->assertNull($this->client()->publishedDefinitionId(2, 1, 9, 171));
    }
}

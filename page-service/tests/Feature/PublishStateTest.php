<?php

namespace Tests\Feature;

use App\Page\Platform\CompanyClient;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * RT3 R1：从栏目页「发布表单」的表单，发布记录里没有表单版本号，自定义页面以前把它当成「没发布」。
 * 现在按平台填单页的口径取栏目最新的那一版；拿不到时分清是没权限、没发布还是问不到。
 */
class PublishStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['page.company_url' => 'http://company.test', 'page.forms_url' => 'http://forms.test']);
        $this->app->forgetInstance(CompanyClient::class);
        $this->app->forgetInstance(\App\Page\Platform\FormsClient::class);
        $this->app->make(CompanyContext::class)->set(7);
    }

    private function client(): CompanyClient
    {
        return $this->app->make(CompanyClient::class);
    }

    private function fake(int $status, array $publish, ?array $definition = null): void
    {
        Http::fake([
            'company.test/api/v1/system-apps/3/columns/5/publish' => Http::response($publish, $status),
            'forms.test/api/v1/forms/designer/definitions*' => Http::response(['definition' => $definition]),
        ]);
    }

    public function test_pinned_definition_is_used_as_is(): void
    {
        $this->fake(200, ['id' => 1, 'definition_id' => 41]);
        $this->assertSame(['definition_id' => 41, 'problem' => null], $this->client()->publishState(9, 3, 5));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'forms.test'));
    }

    public function test_publish_without_definition_falls_back_to_latest_of_that_column(): void
    {
        $this->fake(200, ['id' => 1, 'definition_id' => null], ['id' => 88, 'system_id' => 3, 'column_id' => 5]);
        $this->assertSame(88, $this->client()->publishedDefinitionId(9, 3, 5));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'forms.test') && $r['system_id'] == 3 && $r['column_id'] == 5
            && $r->header('X-Company-Id') === ['7']);
    }

    public function test_definition_of_another_column_is_not_accepted(): void
    {
        $this->fake(200, ['id' => 1, 'definition_id' => null], ['id' => 88, 'system_id' => 3, 'column_id' => 6]);
        $this->assertSame(['definition_id' => null, 'problem' => 'no_definition'], $this->client()->publishState(9, 3, 5));
    }

    public function test_no_design_permission_is_forbidden(): void
    {
        $this->fake(403, ['message' => 'no']);
        $this->assertSame('forbidden', $this->client()->publishState(9, 3, 5)['problem']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'forms.test'));
    }

    public function test_never_published_is_unpublished(): void
    {
        $this->fake(200, ['id' => null, 'definition_id' => null]);
        $this->assertSame('unpublished', $this->client()->publishState(9, 3, 5)['problem']);
    }

    public function test_service_error_is_unavailable(): void
    {
        $this->fake(500, []);
        $this->assertSame('unavailable', $this->client()->publishState(9, 3, 5)['problem']);
    }
}

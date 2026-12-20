<?php

namespace Tests\Market;

use App\Market\Http\MarketToolCopyGuard;
use App\Market\MarketToolPolicy;
use App\Models\AiTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** 市场工具防复制中间件 + URL 剥离 + 联网扫描 */
class MarketToolCopyGuardTest extends TestCase
{
    use RefreshDatabase;

    private function tool(int $company, string $source): AiTool
    {
        return AiTool::query()->create([
            'company_id' => $company, 'key' => 'k'.random_int(1, 1_000_000), 'name' => 't', 'status' => 'published', 'version' => 1,
            'draft' => [], 'source' => $source, 'created_by' => 1,
        ]);
    }

    public function test_current_routes_have_no_customer_copy_endpoint_yet(): void
    {
        // ai-service 现在没有面向客户的工具导出 / 复制路由；将来加了，routes/market.php 会自动给它挂上中间件
        foreach (Route::getRoutes()->getRoutes() as $r) {
            if (preg_match(MarketToolCopyGuard::PATTERN, $r->uri()) === 1) {
                $this->assertContains(MarketToolCopyGuard::class, $r->middleware());
            }
        }
        $this->assertTrue(true);
    }

    public function test_guard_blocks_copy_and_export_of_market_tools(): void
    {
        Route::post('api/v1/ai/tools/{tool}/copy', fn () => response()->json(['code' => 'OK']))->whereNumber('tool');
        Route::get('api/v1/ai/tools/{tool}/export', fn () => response()->json(['code' => 'OK']))->whereNumber('tool');
        Route::post('api/v1/ai/tools/{tool}/publish-x', fn () => response()->json(['code' => 'OK']))->whereNumber('tool');
        $this->assertSame(2, MarketToolCopyGuard::attach(Route::getRoutes()->getRoutes()));
        // 重复挂不会叠加
        $this->assertSame(0, MarketToolCopyGuard::attach(Route::getRoutes()->getRoutes()));

        $market = $this->tool(7, AiTool::SOURCE_MARKET);
        $own = $this->tool(7, AiTool::SOURCE_CUSTOM);
        $h = ['X-Company-Id' => '7'];

        $this->postJson("/api/v1/ai/tools/{$market->id}/copy", [], $h)->assertStatus(403)->assertJsonPath('code', 'MARKET_TOOL_COPY_FORBIDDEN');
        $this->getJson("/api/v1/ai/tools/{$market->id}/export", $h)->assertStatus(403)->assertJsonPath('code', 'MARKET_TOOL_COPY_FORBIDDEN');
        $this->postJson("/api/v1/ai/tools/{$own->id}/copy", [], $h)->assertOk();
        // 别家企业的工具号不按市场工具处理（交给原控制器按企业判 404）
        $this->postJson("/api/v1/ai/tools/{$market->id}/copy", [], ['X-Company-Id' => '8'])->assertOk();
        $this->postJson("/api/v1/ai/tools/{$market->id}/publish-x", [], $h)->assertOk();
    }

    public function test_strip_urls(): void
    {
        $this->assertSame('看这里', MarketToolPolicy::stripUrls('看这里 ![a](https://x.y/z.png)'));
        $this->assertSame('详情', MarketToolPolicy::stripUrls('[详情](https://x.y/z)'));
        $this->assertSame('地址：，完', MarketToolPolicy::stripUrls('地址：https://x.y/z?a=1，完'));
        $this->assertSame('图', MarketToolPolicy::stripUrls('图<img src="https://x.y/a.png">'));
        $this->assertSame(['a' => ['b' => '']], MarketToolPolicy::stripUrls(['a' => ['b' => 'www.evil.com/q']]));
        $this->assertSame('邮箱 a@b.com 不动', MarketToolPolicy::stripUrls('邮箱 a@b.com 不动'));
        $this->assertSame(42, MarketToolPolicy::stripUrls(42));
    }

    public function test_network_scan(): void
    {
        $this->assertNull(MarketToolPolicy::networkUse(['logic' => ['mode' => 'prompt']]));
        $this->assertNotNull(MarketToolPolicy::networkUse(['logic' => ['mode' => 'http']]));
        $this->assertNotNull(MarketToolPolicy::networkUse(['logic' => ['mode' => 'workflow', 'workflow' => ['nodes' => [['id' => 'n1', 'type' => 'web_search']]]]]));
        $this->assertNotNull(MarketToolPolicy::networkUse(['logic' => ['mode' => 'workflow', 'workflow' => ['nodes' => [['id' => 'n1', 'type' => 'llm', 'config' => ['tools' => ['x']]]]]]]));
    }
}

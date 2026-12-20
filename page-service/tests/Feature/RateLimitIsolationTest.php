<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * S06-7：限流按「企业 + 人」各算各的。把本服务每一条带限流的路由都真走一遍（不是抽查），看三个人的剩余次数：
 * 同一家企业的两个人、另一家企业的人，谁也不占谁的。修之前各家共用一个计数，这里会失败。
 */
class RateLimitIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const LIMITERS = ['page-api', 'page-query', 'page-assist-poll', 'page-assist-send', 'page-build'];

    private const PUBLIC_ROUTES = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);   // 中间件别名是它登记到路由上的
        Http::fake(fn () => Http::response(['message' => 'stub'], 500));
    }

    public function test_every_throttled_route_counts_per_company_and_user(): void
    {
        $checked = 0;
        $shared = [];
        foreach (Route::getRoutes() as $route) {
            $limits = $this->limits($route, self::LIMITERS);
            if ($limits === [] || in_array($route->uri(), self::PUBLIC_ROUTES, true)) {
                continue;
            }
            $method = $route->methods()[0];
            $uri = '/'.preg_replace_callback('/\{([^}?]+)\??\}/', static fn (array $m): string => self::sample((string) ($route->wheres[$m[1]] ?? '.*')), $route->uri());
            Cache::flush();
            $left = [];
            foreach ([[7, 70], [8, 80], [7, 71], [7, 70]] as [$company, $user]) {
                $r = $this->flushHeaders()->json($method, $uri, [], $this->who($route->uri(), $company, $user));
                $left[] = $r->headers->get('X-RateLimit-Remaining');
            }
            $this->assertNotNull($left[0], "{$method} {$uri} 没走到限流，状态 {$r->getStatusCode()}");
            [$first, $otherCompany, $colleague, $again] = array_map('intval', $left);
            if ($otherCompany !== $first || $colleague !== $first || $again !== $first - 1) {
                $shared[] = "{$method} {$uri} [".implode(',', $limits).'] '.implode('/', $left);
            }
            $checked++;
        }
        $this->assertSame([], $shared, '这些接口几家企业共用一个限流计数');
        $this->assertGreaterThanOrEqual(20, $checked);
        fwrite(STDERR, "[限流实测] {$checked} 条路由\n");
    }

    /** 给路由参数找一个合规的值 */
    private static function sample(string $pattern): string
    {
        foreach (['1', '12', 'a', 'ab', 'abc', 'ABC', 'ABC0000001', 'abcdefghij0123456789', str_repeat('a', 24), str_repeat('a', 32), str_repeat('a', 64), '2026-12', '2026-12-01', ...explode('|', trim($pattern, '()'))] as $v) {
            if (preg_match('#^(?:'.$pattern.')$#', $v) === 1) {
                return $v;
            }
        }
        self::fail('没有合适的参数值：'.$pattern);
    }

    /** @return list<string> 这条路由挂的限流（展开中间件组、去掉 withoutMiddleware 的） */
    private function limits(\Illuminate\Routing\Route $route, array $names): array
    {
        $out = [];
        foreach (app('router')->gatherRouteMiddleware($route) as $m) {
            if (is_string($m) && str_contains($m, 'ThrottleRequests:') && in_array($name = explode(':', $m, 2)[1], $names, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    private function who(string $uri, int $company, int $user): array
    {
        $token = str_starts_with($uri, 'api/v1/page-internal') ? ['X-Ai-Internal-Token' => (string) config('assistant.page_internal_ai_token')] : ['X-Page-Gateway-Token' => 'test-internal-token'];

        return $token + ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }
}

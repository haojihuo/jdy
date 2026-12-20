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

    private const LIMITERS = ['survey-submit', 'survey-upload'];

    private const PUBLIC_ROUTES = ['api/v1/survey-public/{code}/responses', 'api/v1/survey-public/{code}/files', 'api/v1/survey-public/{code}'];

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
        $this->assertGreaterThanOrEqual(2, $checked);
        fwrite(STDERR, "[限流实测] {$checked} 条路由\n");
    }

    /** 不登录的接口按真实来源地址算：从网关 / 本机 nginx 来的看它转述的地址；别处直连进来自己写的地址不算数 */
    public function test_public_routes_count_by_real_client_ip(): void
    {
        foreach (self::PUBLIC_ROUTES as $uri) {
            $route = collect(Route::getRoutes()->getRoutes())->first(static fn ($r): bool => $r->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $path = '/'.preg_replace('/\{[^}]+\}/', 'abcdefghij0123456789', str_replace('{n}', '1', $uri));
            $hit = function (string $from, string $forwarded) use ($route, $path): int {
                $r = $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => $from])->json($route->methods()[0], $path, [], ['X-Forwarded-For' => $forwarded, 'X-Real-IP' => $forwarded]);
                $this->assertNotNull($r->headers->get('X-RateLimit-Remaining'), $path.' '.$r->getStatusCode());

                return (int) $r->headers->get('X-RateLimit-Remaining');
            };
            Cache::flush();
            $first = $hit('127.0.0.1', '198.51.100.1');
            $this->assertSame($first, $hit('127.0.0.1', '198.51.100.2'), $uri);
            $this->assertSame($first - 1, $hit('127.0.0.1', '198.51.100.1'), $uri);
            $this->assertSame($first - 2, $hit('127.0.0.1', '1.2.3.4, 198.51.100.1'), $uri.' 前面多写一段也没用');
            $this->assertSame($first, $hit('203.0.113.9', '198.51.100.3'), $uri);
            $this->assertSame($first - 1, $hit('203.0.113.9', '198.51.100.4'), $uri.' 自己写的地址不算数');
        }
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
        return ['X-Gateway-Internal-Token' => (string) config('survey.gateway_token'), 'X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user, 'X-Company-Role' => 'super_admin', 'X-Platform-Admin' => '1'];
    }
}

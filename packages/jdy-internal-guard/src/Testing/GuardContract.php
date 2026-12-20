<?php

declare(strict_types=1);

namespace Jdy2\InternalGuard\Testing;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Jdy2\InternalGuard\InternalGuard;

/**
 * S19 M2：拦截档下，除白名单外的每一条路由，不带 / 带错 / 本服务没配口令都必须 403，且进不了业务代码。
 * 各服务在自己的测试里 use 这个 trait，跑的是本服务真实的路由表：以后新加的接口忘了考虑口令，默认就是被拦的，不会漏出去。
 */
trait GuardContract
{
    private string $guardToken = 'guard-test-token-0123456789';

    /** 部署时的应用目录名，例如 oss-service */
    abstract protected function guardedService(): string;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(class_exists(InternalGuard::class), '缺共用包 packages/jdy-internal-guard');
        config(['internal_guard.mode' => 'enforce', 'internal_guard.service' => $this->guardedService()]);
        foreach (InternalGuard::spec()['tokens'] as $token) {
            foreach (array_slice($token, 1) as $key) {
                config([$key => $this->guardToken]);
            }
        }
    }

    /** @return list<array{0: string, 1: string, 2: \Illuminate\Routing\Route}> [方法, 路径, 路由] */
    private function routes(bool $public): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if ((InternalGuard::publicReason($route, InternalGuard::spec()) !== null) === $public) {
                $uri = (string) preg_replace(['/\{[^}]*\?\}/', '/\{[^}]+\}/'], ['', '1'], $route->uri());
                $out[] = [array_values(array_diff($route->methods(), ['HEAD']))[0], '/'.ltrim($uri, '/'), $route];
            }
        }

        return $out;
    }

    /** @param array<string, string> $headers */
    private function code(string $method, string $path, array $headers = []): string
    {
        $request = Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMPANY_ID' => '1', 'HTTP_X_USER_ID' => '1']);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->app->make(InternalGuard::class)->handle($request, static fn () => response()->json(['code' => 'PASSED']));

        return (string) ($response->getData(true)['code'] ?? '');
    }

    public function test_every_protected_route_rejects_missing_wrong_and_unconfigured_tokens(): void
    {
        $routes = $this->routes(false);
        $this->assertNotEmpty($routes);
        foreach ($routes as [$method, $path, $route]) {
            $label = $method.' '.$route->uri();
            $creds = InternalGuard::credentials($route, InternalGuard::spec());
            $this->assertNotSame([], $creds, $label);
            try {
                Route::getRoutes()->match(Request::create($path, $method));
            } catch (\Throwable) {
                continue; // 参数有格式约束、拼不出合法路径的：由命令行的状态检查覆盖
            }
            $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path), $label.' 不带口令');
            foreach ($creds as [$header]) {
                $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, [$header => '']), $label.' 口令为空');
                $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, [$header => 'wrong']), $label.' 口令不对');
                $this->assertSame('PASSED', $this->code($method, $path, [$header => $this->guardToken]), $label.' 口令正确');
            }
            $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, ['X-Nobody-Token' => $this->guardToken]), $label.' 别的请求头');
        }
        // 本服务的口令没配：拦截档一律拒绝，不放行
        foreach (InternalGuard::spec()['tokens'] as $token) {
            foreach (array_slice($token, 1) as $key) {
                config([$key => '']);
            }
        }
        [$method, $path, $route] = $routes[0];
        foreach (InternalGuard::credentials($route, InternalGuard::spec()) as [$header]) {
            $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, [$header => '']));
            $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, [$header => $this->guardToken]));
        }
    }

    /**
     * 对照表认的口令，必须和路由自己那道口令检查认的是同一把，否则拦截档会把合法的调用方挡掉。
     * 看中间件源码里写的请求头和配置键；2026-12-16 业务链路里就是这样漏了安装器的市场接口。
     */
    public function test_route_tokens_agree_with_the_service_own_middleware(): void
    {
        $spec = InternalGuard::spec();
        $heads = array_map(static fn ($t) => strtolower($t[0]), $spec['tokens']);
        $keys = array_merge(...array_values(array_map(static fn ($t) => array_slice($t, 1), $spec['tokens'])));
        $alias = $this->app->make('router')->getMiddleware();
        $bad = [];
        foreach ($this->routes(false) as [$method, , $route]) {
            $creds = InternalGuard::credentials($route, $spec);
            $agree = [];
            foreach ((array) $route->middleware() as $name) {
                $class = is_string($name) ? ($alias[explode(':', $name, 2)[0]] ?? explode(':', $name, 2)[0]) : '';
                $file = is_string($class) && class_exists($class) ? (string) (new \ReflectionClass($class))->getFileName() : '';
                if ($file === '' || str_contains($file, '/vendor/') || class_basename($class) === 'AiAccessControl') { // 它管的是角色，内部口令那段只对内部分组生效
                    continue;
                }
                $src = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string) file_get_contents($file));
                preg_match_all('/[\'"](X-[A-Za-z0-9-]+-Token)[\'"]/', $src, $m);
                $own = array_intersect(array_map('strtolower', $m[1]), $heads);
                $ownKeys = array_filter($keys, static fn ($k) => str_contains($src, "'".$k."'"));
                if ($own === [] && $ownKeys === []) {
                    continue; // 不验口令的中间件
                }
                $agree[] = ($own === [] || array_intersect($own, array_map(static fn ($c) => strtolower($c[0]), $creds)) !== [])
                    && ($ownKeys === [] || array_intersect($ownKeys, array_column($creds, 1)) !== []);
            }
            // 有的接口自己要两把口令，这层只验其中一把，所以对上一道就行
            if ($agree !== [] && ! in_array(true, $agree, true)) {
                $bad[] = $method.' '.$route->uri();
            }
        }
        $this->assertSame([], array_values(array_unique($bad)));
    }

    public function test_public_list_matches_real_routes_and_stays_open(): void
    {
        $spec = InternalGuard::spec();
        $known = [];
        foreach ($this->routes(true) as [$method, $path, $route]) {
            $known[] = $method.' '.$route->uri();
            $this->assertSame('PASSED', $this->code($method, $path), $method.' '.$route->uri());
        }
        foreach (array_keys($spec['public']) as $label) {
            $this->assertContains($label, $known, '白名单里有一条已经不存在的接口');
        }
    }

    public function test_modes(): void
    {
        [$method, $path] = $this->routes(false)[0];
        foreach (['enforce' => 'INTERNAL_TOKEN_REQUIRED', 'log' => 'PASSED', 'off' => 'PASSED', 'typo' => 'PASSED'] as $mode => $want) {
            config(['internal_guard.mode' => $mode]);
            $this->assertSame($want, $this->code($method, $path), $mode);
        }
        // 没登记的服务：一把口令都不认
        config(['internal_guard.mode' => 'enforce', 'internal_guard.service' => 'nobody-service']);
        $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path));
        $this->assertTrue($this->app->make(Kernel::class)->hasMiddleware(InternalGuard::class), '没挂成全局中间件');
    }
}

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
     * 对照表认的口令，必须和接口自己那道口令检查认的是同一把，否则拦截档会把合法的调用方挡掉。
     * 看中间件和控制器方法的源码里读了哪个口令头、哪个配置键；对照表里根本没登记的口令头也算对不上。
     * 漏过两回：2026-12-16 安装器的市场接口；2026-12-23 安装器的实时用量（口令在控制器里验）、计费的成本接口、官网的签名转发。
     */
    public function test_route_tokens_agree_with_the_service_own_checks(): void
    {
        $spec = InternalGuard::spec();
        $keys = array_merge(...array_values(array_map(static fn ($t) => array_slice($t, 1), $spec['tokens'])));
        $also = array_map('strtolower', array_keys($spec['also'] ?? []));
        $bad = [];
        foreach ($this->routes(false) as [$method, , $route]) {
            $creds = InternalGuard::credentials($route, $spec);
            $agree = [];
            foreach ($this->ownChecks($route) as $src) {
                preg_match_all('/[\'"](X-[A-Za-z0-9-]+-Token)[\'"]/', $src, $m);
                $own = array_diff(array_map('strtolower', $m[1]), $also);
                $ownKeys = array_filter($keys, static fn ($k) => str_contains($src, "'".$k."'"));
                $signed = str_contains($src, 'hash_equals') && preg_match('/[\'"][\w-]*Sign(ature)?[\'"]/', $src) === 1;
                if ($own === [] && $ownKeys === [] && ! $signed) {
                    continue; // 不验口令的
                }
                $agree[] = ! ($signed && $own === [] && $ownKeys === []) // 只验签名的接口，调用方没有口令可带：该进白名单
                    && ($own === [] || array_intersect($own, array_map(static fn ($c) => strtolower($c[0]), $creds)) !== [])
                    && ($ownKeys === [] || array_intersect($ownKeys, array_column($creds, 1)) !== []);
            }
            // 有的接口自己要两把口令，这层只验其中一把，所以对上一道就行
            if ($agree !== [] && ! in_array(true, $agree, true)) {
                $bad[] = $method.' '.$route->uri();
            }
        }
        $this->assertSame([], array_values(array_unique($bad)), '这些接口自己认的口令和对照表不一致');
    }

    /** @return list<string> 这条路由自己的中间件，以及控制器方法（含同一个类里被它调用的方法）的源码，去掉注释 */
    private function ownChecks(\Illuminate\Routing\Route $route): array
    {
        $strip = static fn (string $s): string => (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $s);
        $alias = $this->app->make('router')->getMiddleware();
        $out = [];
        foreach ((array) $route->middleware() as $name) {
            $name = is_string($name) ? explode(':', $name, 2)[0] : '';
            $class = $alias[$name] ?? $name;
            $file = is_string($class) && class_exists($class) ? (string) (new \ReflectionClass($class))->getFileName() : '';
            if ($file !== '' && ! str_contains($file, '/vendor/') && class_basename($class) !== 'AiAccessControl') { // 它管的是角色，内部口令那段只对内部分组生效
                $out[] = $strip((string) file_get_contents($file));
            }
        }
        [$class, $method] = array_pad(explode('@', $route->getActionName(), 2), 2, '__invoke');
        $todo = [$method];
        $seen = [];
        $src = '';
        while (class_exists($class) && ($one = array_pop($todo)) !== null) {
            if (isset($seen[$one]) || ! method_exists($class, $one)) {
                continue;
            }
            $seen[$one] = true;
            $r = new \ReflectionMethod($class, $one);
            $file = (string) $r->getFileName();
            if ($file === '' || str_contains($file, '/vendor/')) {
                continue;
            }
            $body = $strip(implode('', array_slice((array) file($file), $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1)));
            $src .= $body;
            preg_match_all('/(?:\$this->|self::|static::)(\w+)\(/', $body, $m);
            array_push($todo, ...$m[1]);
        }

        return $src === '' ? $out : [...$out, $src];
    }

    /** 单独登记的接口：路由真的存在，写的口令名也在 tokens 里（写错名字会在请求时报错） */
    public function test_registry_names_are_real(): void
    {
        $spec = InternalGuard::spec();
        $labels = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $m) {
                $labels[$m.' '.$route->uri()] = true;
            }
        }
        foreach ($spec['routes'] ?? [] as $label => $names) {
            $this->assertArrayHasKey($label, $labels, '单独登记的接口已经不存在');
        }
        foreach ([$spec['default'], ...array_values($spec['by'] ?? []), ...array_values($spec['routes'] ?? [])] as $names) {
            $this->assertNotSame([], $names);
            $this->assertSame([], array_diff($names, array_keys($spec['tokens'])));
        }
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

    /** 只记录档：放行；同类只记一条；整个服务有总数上限；日志里没有口令值、请求内容和企业用户编号 */
    public function test_log_mode_lets_through_and_keeps_the_log_small_and_clean(): void
    {
        config(['internal_guard.mode' => 'log', 'internal_guard.log_max' => 5]);
        \Illuminate\Support\Facades\Cache::flush();
        $lines = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, static function ($e) use (&$lines): void {
            if (str_starts_with($e->message, 'internal_guard.')) {
                $lines[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        });
        [$method, $path, $route] = $this->routes(false)[0];
        [$header] = InternalGuard::credentials($route, InternalGuard::spec())[0];
        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('PASSED', $this->code($method, $path.'?secret=body-7788', [$header => 'wrong-token-5566', 'X-Service-Name' => 'caller-a']));
        }
        $this->assertCount(1, $lines, '同类只记一条');
        $this->assertStringStartsWith('internal_guard.mismatch ', $lines[0]);
        $this->assertStringContainsString('caller-a', $lines[0]);
        $this->assertStringContainsString($route->uri(), $lines[0]);
        for ($i = 0; $i < 50; $i++) { // 调用方名字每次都换，也刷不爆
            $this->assertSame('PASSED', $this->code($method, $path, ['X-Service-Name' => 'flood-'.$i]));
        }
        $this->assertCount(5, $lines, '总数上限');
        $this->assertStringContainsString('more_hidden', $lines[4]);
        foreach (['wrong-token-5566', 'body-7788', $this->guardToken] as $secret) {
            $this->assertStringNotContainsString($secret, implode("\n", $lines));
        }
        $this->assertSame(['service', 'route', 'caller', 'agent', 'ip', 'mode'], array_keys(json_decode(substr($lines[0], strpos($lines[0], '{')), true)));
    }

    /** 只记录档：缓存坏了、日志写不进去，请求照样放行 */
    public function test_log_mode_never_breaks_a_request(): void
    {
        config(['internal_guard.mode' => 'log']);
        [$method, $path] = $this->routes(false)[0];
        \Illuminate\Support\Facades\Cache::shouldReceive('get')->andThrow(new \RuntimeException('cache down'));
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->andThrow(new \RuntimeException('disk full'));
        for ($i = 0; $i < 300; $i++) {
            $this->assertSame('PASSED', $this->code($method, $path));
        }
    }
}

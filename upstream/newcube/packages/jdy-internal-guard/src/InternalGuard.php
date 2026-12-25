<?php

declare(strict_types=1);

namespace Jdy2\InternalGuard;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route as Router;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 全局中间件：请求必须来自网关或合法的内部服务，并带着对的口令（S19 M2）。
 *
 * 各服务完全信任 X-Company-Id / X-User-Id 这些身份头，以前只靠「只监听 127.0.0.1」挡外人：本机任何能发 HTTP 的代码
 * （别的服务的 SSRF、被拿下的进程）都能冒充任何企业的任何人。多台服务器部署时这些端口在内网上也能连到。
 *
 * 三档见 config/internal_guard.php；每个服务认哪些口令、白名单和理由见 config/services.php。
 * 判断按「路由定义」做，不看请求路径长什么样；不在白名单里的接口一律要口令。服务没登记 = 一把口令都不认，拦截档下全部拒绝。
 */
final class InternalGuard
{
    public const MODES = ['off', 'log', 'enforce'];

    /** 每个服务都有的公开接口 */
    public const COMMON_PUBLIC = [
        'GET /' => '框架首页，没有业务内容',
        'GET up' => '健康检查',
        'GET health' => '健康检查',
        'GET healthz' => '健康检查',
        'GET storage/{path}' => '文件下载：oss 的附件地址由 oss 自己验签名和有效期（XD）；其他服务是框架自带的签名临时地址，签名不对一律拒绝',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $mode = self::mode();
        // 浏览器跨域预检不带自定义头，也不会执行业务代码
        if ($mode === 'off' || $request->isMethod('OPTIONS')) {
            return $next($request);
        }

        try {
            $route = Router::getRoutes()->match($request);
        } catch (Throwable) {
            return $next($request); // 没有这条路由 / 方法不对：框架自己回 404 / 405，不会执行业务代码
        }
        try {
            $reason = $this->reasonFor($request, $route);
            if ($reason !== null) {
                $this->record($request, $route, $reason, $mode);
            }
        } catch (Throwable $e) {
            if ($mode === 'enforce') {
                throw $e;
            }
            $reason = null; // 只记录档：检查自己出错也绝不影响正常请求
        }

        return $reason !== null && $mode === 'enforce'
            ? response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => '请求必须经由网关或内部服务发起'], 403)
            : $next($request);
    }

    /** @return 'not_configured'|'missing'|'mismatch'|null 公开接口、口令对的回 null */
    private function reasonFor(Request $request, Route $route): ?string
    {
        $spec = self::spec();

        return self::publicReason($route, $spec) !== null ? null : $this->verdict($request, $route, $spec);
    }

    public static function mode(): string
    {
        $mode = (string) config('internal_guard.mode', 'log');

        return in_array($mode, self::MODES, true) ? $mode : 'log';
    }

    public static function service(): string
    {
        $name = (string) config('internal_guard.service', '');

        return $name !== '' ? $name : basename(base_path());
    }

    /** @return array<string, mixed> 没登记的服务回空数组（= 没有任何口令能过） */
    public static function spec(): array
    {
        static $all = null;
        $all ??= require __DIR__.'/../config/services.php';

        return $all[self::service()] ?? [];
    }

    /** 白名单里的理由；不在白名单回 null */
    public static function publicReason(Route $route, array $spec): ?string
    {
        $uri = $route->uri();
        $why = null;
        foreach (self::methods($route) as $method) {
            $key = $method.' '.$uri;
            $why = self::COMMON_PUBLIC[$key] ?? $spec['public'][$key] ?? null;
            if ($why === null) {
                foreach (self::middlewareNames($route) as $name) {
                    $why ??= $spec['public_by'][$name] ?? null;
                }
            }
            if ($why === null) {
                return null; // 一条路由登记了多个方法时，每个方法都要在白名单里
            }
        }

        return $why;
    }

    /**
     * 这条路由认哪几把口令。
     *
     * @return list<array{0: string, 1: string}> [请求头, 配置键]
     */
    public static function credentials(Route $route, array $spec): array
    {
        $names = $spec['default'] ?? [];
        $mw = self::middlewareNames($route);
        foreach ($spec['by'] ?? [] as $middleware => $tokens) {
            if (in_array($middleware, $mw, true)) {
                $names = $tokens;
                break;
            }
        }
        // 单独登记的接口优先。一条路由有几个方法时，每个方法都登记了才算，漏一个就还按上面的
        $own = array_map(static fn ($m) => $spec['routes'][$m.' '.$route->uri()] ?? null, self::methods($route));
        if ($own !== [] && ! in_array(null, $own, true)) {
            $names = array_values(array_unique(array_merge(...$own)));
        }
        $out = [];
        foreach ($names as $name) {
            $token = $spec['tokens'][$name];
            foreach (array_slice($token, 1) as $key) {
                $out[] = [$token[0], $key];
            }
        }

        return $out;
    }

    /** @return 'not_configured'|'missing'|'mismatch'|null */
    private function verdict(Request $request, Route $route, array $spec): ?string
    {
        $configured = false;
        $given = false;
        foreach (self::credentials($route, $spec) as [$header, $key]) {
            $value = trim((string) $request->headers->get($header, ''));
            $given = $given || $value !== '';
            $expected = config($key);
            $expected = is_string($expected) ? trim($expected) : '';
            if ($expected === '') {
                continue;
            }
            $configured = true;
            if ($value !== '' && hash_equals($expected, $value)) {
                return null;
            }
        }

        return ! $configured ? 'not_configured' : ($given ? 'mismatch' : 'missing');
    }

    private function record(Request $request, Route $route, string $reason, string $mode): void
    {
        $caller = substr((string) preg_replace('/[^\w.\/ -]/', '', (string) $request->headers->get('X-Service-Name', '')), 0, 48);
        $agent = substr((string) preg_replace('/[^\w.\/ ();-]/', '', (string) $request->userAgent()), 0, 60);
        $label = $request->method().' '.$route->uri();
        $seconds = (int) config('internal_guard.log_interval', 60);
        $max = (int) config('internal_guard.log_max', 60);
        $total = 'internal-guard:total:'.self::service();
        $last = false;
        try {
            // 同一接口、原因、调用方一段时间只记一条；调用方名字是对方随便写的，所以整个服务另有总数上限，免得刷爆日志
            if ((int) Cache::get($total, 0) >= $max
                || ! Cache::add('internal-guard:'.sha1(self::service().$label.$reason.$caller.$agent), 1, $seconds)) {
                return;
            }
            Cache::add($total, 0, $seconds);
            $last = (int) Cache::increment($total) >= $max;
        } catch (Throwable) {
            if (random_int(1, 100) !== 1) { // 缓存不可用：没法去重，只抽百分之一记
                return;
            }
        }

        // 不记口令值，也不记原始路径和参数（里面可能有单号、手机号）；记来源是为了找出还没带口令的调用方
        Log::warning('internal_guard.'.$reason, [
            'service' => self::service(),
            'route' => $label,
            'caller' => $caller,
            'agent' => $agent,
            'ip' => (string) $request->server->get('REMOTE_ADDR', ''),
            'mode' => $mode,
        ] + ($last ? ['more_hidden' => true] : [])); // 到上限了：这段时间后面的不再记
    }

    /** @return list<string> */
    private static function methods(Route $route): array
    {
        return array_values(array_diff($route->methods(), ['HEAD']));
    }

    /**
     * 路由和路由组上声明的中间件：去掉参数，类名只留最后一段；写的是别名时，别名和它指向的类名都给出来。
     * 用 middleware() 不用 gatherMiddleware()：后者会为了取控制器中间件把控制器实例化一遍。
     *
     * @return list<string>
     */
    public static function middlewareNames(Route $route): array
    {
        $alias = Router::getMiddleware();
        $out = [];
        foreach ((array) $route->middleware() as $name) {
            if (is_string($name)) {
                $name = explode(':', $name, 2)[0];
                foreach (array_unique([$name, is_string($alias[$name] ?? null) ? $alias[$name] : $name]) as $one) {
                    $out[] = ($p = strrpos($one, '\\')) === false ? $one : substr($one, $p + 1);
                }
            }
        }

        return array_values(array_unique($out));
    }
}

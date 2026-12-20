<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2PrintServiceGuard;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 审计修复（D 包）给 print-service 的 overlay 新增文件，providers.php 加一行锚点（patches.d/40-dataplane.mjs）。
 *
 *  1. Jdy2PrintServiceGuard 挂到 api 组：
 *     - Z-146 模板保存时去掉会覆盖文档元数据的顶层键（system_id、created_by、_id 等）和 Mongo 不接受的键名；
 *     - Z-086 导出请求体大小上限。
 *  2. 渲染阶段的规模上限（行列数、合并跨度、子表行数、多子表联接结果）在 App\Support\Jdy2PrintLimits，
 *     由 TemplateRenderService 上的三处锚点调用。
 *  3. Z-145 图片域名白名单里的本机 / 内网地址直接剔除：白名单只应该放自家 oss 的公网域名，
 *     写成 127.0.0.1、内网 IP 等于让打印渲染器（Gotenberg 里的浏览器）去拉内网地址。
 *  4. 契约 2.1（Z-036 / Z-044 配合）：导出时本服务要去 forms 取字段定义、去 company 取成员和部门名字，
 *     上游这两个 client 只带企业头，不带服务间口令——对方打开强制开关后导出就会失败。
 *     这里用全局请求中间件给发往 forms / company 的请求统一补 X-Internal-Service-Token（写法同 B 包在 users / company 的做法），
 *     不逐个改上游 client。口令没配置就不带；调用方自己带了就不动；发往其它地址（如 Gotenberg）的请求不带。
 *
 * 配置在 config/jdy2_print.php，值来自 print-service 的 .env（都不写就是下面的缺省值，量级按「一张 A4 报表模板」放得很宽，正常模板碰不到）：
 *   INTERNAL_SERVICE_TOKEN=…                服务间口令（与 forms / company 同一把；为空不带）
 *   PRINT_EXPORT_MAX_BODY_KB=20480          导出 / 保存请求体上限（模板可能内嵌压缩图片，所以给到 20MB）
 *   PRINT_MAX_ROWS=2000  PRINT_MAX_COLS=200  PRINT_MAX_MERGES=5000
 *   PRINT_MAX_SUBFORM_ROWS=5000             单个子表的行数
 *   PRINT_MAX_JOIN_ROWS=50000               多子表联接（笛卡尔积）展开后的行数
 *   PRINT_TEMPLATE_STRICT_KEYS=false        true = 模板 data 里不认识的顶层键直接丢弃；false = 只记日志
 *   PRINT_IMAGE_HOST_ALLOWLIST=…            上游已有；只填自家 oss 的公网域名
 */
class Jdy2PrintGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 配置在 config/jdy2_print.php（框架自动加载，config:cache 后也有效）。
        // 万一 overlay 只叠了一半、文件没到位：各处读配置都带缺省值，这里补一个空数组，不会因为缺文件 500。
        if (! is_array($this->app['config']->get('jdy2_print'))) {
            $this->app['config']->set('jdy2_print', []);
        }
    }

    public function boot(): void
    {
        Route::pushMiddlewareToGroup('api', Jdy2PrintServiceGuard::class);

        // 单元格、合并、绑定写错格式时渲染会报类型错误（S06-13）：照样记日志，但告诉用户是内容格式不对，不回 500
        $this->callAfterResolving(ExceptionHandler::class, function ($handler): void {
            if (! method_exists($handler, 'renderable')) {
                return;
            }
            $handler->renderable(function (\Throwable $e, $request) {
                $bad = ($e instanceof \TypeError || $e instanceof \ErrorException)
                    && (str_ends_with($e->getFile(), 'TemplateRenderService.php') || str_ends_with($e->getFile(), 'Jdy2PrintLimits.php'));

                return $bad && str_starts_with((string) $request->route()?->uri(), 'api/v1/print-templates/{id}/export')
                    ? response()->json(['message' => '打印模板或数据的格式不对，请检查模板后重试'], 422) : null;
            });
        });

        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            try {
                $token = (string) config('jdy2_print.internal_token', '');
                if ($token === '' || $request->hasHeader('X-Internal-Service-Token')) {
                    return $request;
                }
                foreach ([(string) config('services.forms.url', ''), (string) config('services.company.url', '')] as $base) {
                    if ($base !== '' && self::sameOrigin($request, $base)) {
                        return $request->withHeader('X-Internal-Service-Token', $token);
                    }
                }
            } catch (\Throwable) {
                // 补头失败不能影响请求本身；对方的校验会兜住
            }

            return $request;
        });

        $allowlist = (array) config('services.print.image_host_allowlist', []);
        $kept = [];
        foreach ($allowlist as $host) {
            $host = strtolower(trim((string) $host));
            if ($host === '') {
                continue;
            }
            if ($this->isInternalHost($host)) {
                Log::warning('jdy2.print.image_allowlist_dropped', ['host' => $host]);

                continue;
            }
            $kept[] = $host;
        }
        if (count($kept) !== count($allowlist)) {
            config(['services.print.image_host_allowlist' => $kept]);
        }
    }

    /** 协议、主机、端口都相同才算同一个服务：口令只发给配置里写明的 forms / company 地址 */
    private static function sameOrigin(RequestInterface $request, string $baseUrl): bool
    {
        $parts = parse_url(trim($baseUrl));
        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http')) === 'https' ? 'https' : 'http';
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $uri = $request->getUri();
        $uriScheme = strtolower($uri->getScheme()) === 'https' ? 'https' : 'http';
        $uriPort = (int) ($uri->getPort() ?? ($uriScheme === 'https' ? 443 : 80));

        return $uriScheme === $scheme
            && strtolower($uri->getHost()) === strtolower((string) $parts['host'])
            && $uriPort === $port;
    }

    /** 本机名、IP 字面量（公网 IP 也不收：证书和归属都没法确认）、单标签主机名（内网名） */
    private function isInternalHost(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return ! str_contains($host, '.');
    }
}

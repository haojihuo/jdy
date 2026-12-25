<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2ChunkUploadController;
use App\Http\Controllers\Api\V1\Jdy2ManageScopeController;
use App\Http\Controllers\Api\V1\OssEngineController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\Jdy2DataFactoryGuard;
use App\Http\Middleware\Jdy2OssGuard;
use App\Http\Middleware\Jdy2PrintGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 审计修复（D 包）：文件 / 打印 / 数据工厂三个网关入口的守卫（overlay 新增文件）。
 *
 * 上游这三个 EngineController 只做「登录 + 企业有效」，不判断「这个人能不能动这份资源」：
 *   - Jdy2OssGuard          Z-017 按 id 的读 / 删 / 恢复 / 物理删 / raw / 临时地址先核对文件属于当前企业；purge 限超管；
 *                           Z-009 / Z-037 上传在网关先挡一遍可执行、可同源执行脚本的类型（完整白名单在 oss-service）。
 *   - Jdy2DataFactoryGuard  Z-019 数据工厂通用透传要求有「数据工厂」菜单；Z-041 含 % / internal / .. 的路径一律 404；
 *                           Z-154 及探针等调试接口不再对外。
 *   - Jdy2PrintGuard        Z-040 打印模板写操作要求应用搭建权限，读和导出要求对该栏目有读权限。
 *
 * 另外给 OssEngineController 发往 oss 的请求补 X-Company-Id / X-User-Id，oss-service 侧据此做第二道归属校验。
 * 为什么用全局请求中间件而不是改控制器：上游控制器里十几处 Http::timeout()->get() 各写各的，逐处打锚点太脆。
 * （发往 oss / datafactory / print 的内部口令头 X-Internal-Service-Token 由 A 包的 Jdy2GatewayGuardServiceProvider 统一带，
 *   这里不重复带：两处各读各的配置，容易出现一边有值一边为空、互相覆盖的情况。）
 *
 * 守卫都挂在 api 组末尾，并追加进 Router::$middlewarePriority（排在鉴权之后）——写法与 PlanCenterBridgeServiceProvider 相同，
 * 不能用 Kernel::appendToMiddlewarePriority（会把其它 Provider 加进 api 组的中间件冲掉）。
 *
 * 开关在 config/jdy2_dataplane.php，值来自网关 .env（apply-overlay.sh 写入；都不写就是下面的缺省值）：
 *   OSS_OWNERSHIP_GUARD=enforce            enforce / log / off；log = 只记日志不拒绝
 *   OSS_PURGE_ADMIN_ONLY=true              物理删除只允许企业超管
 *   DATAFACTORY_MENU_GUARD=enforce         enforce / log / off
 *   DATAFACTORY_MENU_ROUTE_KEY=basic-settings_data-factory
 *   DATAFACTORY_MEMBER_READ_EXEMPT=false   true = 聚合页用到的两个只读接口（GET flows、GET flows/{id}/output-data）不要求菜单
 *   DATAFACTORY_SCOPE_GUARD=enforce        enforce / off；off = 有数据工厂菜单就能管全企业的流
 *   MANAGE_NEED_MAINTAIN=false             true = 改数据工厂、改二维码还要「表单设计维护」权限（缺省只看可搭建范围）
 *   PRINT_WRITE_GUARD=enforce              enforce / log / off
 *   PRINT_READ_GUARD=enforce               enforce / log / off
 *   OSS_PLATFORM_CERT_READ=true            平台企业里能打开企业认证审核 / 客户管理的人，可只读客户企业的认证材料（业务域 company-cert）
 */
class Jdy2DataPlaneGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 开关在 config/jdy2_dataplane.php（框架自动加载，config:cache 后也有效）。
        // 万一 overlay 只叠了一半、文件没到位：三个守卫读配置都带缺省值（更严的那一档），这里补一个空数组，不会因为缺文件 500。
        if (! is_array($this->app['config']->get('jdy2_dataplane'))) {
            $this->app['config']->set('jdy2_dataplane', []);
        }
    }

    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        if (! in_array(AuthenticateWithUsersServiceToken::class, $router->middlewarePriority, true)) {
            $router->middlewarePriority[] = AuthenticateWithUsersServiceToken::class;
        }
        foreach ([Jdy2OssGuard::class, Jdy2DataFactoryGuard::class, Jdy2PrintGuard::class] as $mw) {
            Route::pushMiddlewareToGroup('api', $mw);
            if (! in_array($mw, $router->middlewarePriority, true)) {
                $router->middlewarePriority[] = $mw;
            }
        }

        // 大文件分片上传（overlay 新增接口）；中间件和上游 POST /oss/files 同一组
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])
            ->prefix('api/v1/oss/uploads')->group(function (): void {
                Route::post('/', [Jdy2ChunkUploadController::class, 'store']);
                Route::post('/{uploadId}/parts/{n}', [Jdy2ChunkUploadController::class, 'part'])->where(['uploadId' => '[a-f0-9]{32}', 'n' => '[0-9]{1,5}']);
                Route::post('/{uploadId}/complete', [Jdy2ChunkUploadController::class, 'complete'])->where('uploadId', '[a-f0-9]{32}');
                Route::delete('/{uploadId}', [Jdy2ChunkUploadController::class, 'destroy'])->where('uploadId', '[a-f0-9]{32}');
            });

        // XL：二维码、消息中心不经过网关，拿登录人的凭证来问他能管什么
        Route::middleware(['api', 'users.service.token.auth'])->get('api/v1/auth/manage-scope', [Jdy2ManageScopeController::class, 'show']);

        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            return self::decorateOutgoing($request);
        });
    }

    /**
     * OssEngineController 发往 oss 的请求补当前企业和用户。只补不改：调用方自己带了同名头就不动。
     */
    private static function decorateOutgoing(RequestInterface $request): RequestInterface
    {
        try {
            $target = self::authority($request->getUri()->getScheme(), $request->getUri()->getHost(), $request->getUri()->getPort());
            // XL（RG-2）：数据工厂按可搭建范围管；一律覆盖，不认客户端带的
            if ($target !== '' && $target === self::authorityOfUrl((string) config('atomic.data_factory_url')) && app()->bound('request')) {
                $scope = request()->attributes->get(Jdy2DataFactoryGuard::SCOPE_ATTR);

                return is_string($scope) ? $request->withHeader('X-Jdy2-Design-Scope', $scope) : $request->withoutHeader('X-Jdy2-Design-Scope');
            }
            $oss = self::authorityOfUrl((string) config('atomic.oss_url'));
            if ($target === '' || $oss === '' || $target !== $oss) {
                return $request;
            }

            // 只给 OssEngineController 补企业头：企业认证审核（CompanyCertEngineController）是平台方读别家企业的文件，
            // 补了头反而会被 oss-service 的归属校验挡掉。
            if (! $request->hasHeader('X-Company-Id') && app()->bound('request')) {
                $current = request();
                $action = (string) ($current->route()?->getActionName() ?? '');
                // 平台方查看客户企业认证材料（Jdy2OssGuard 已核对过身份和业务域，R3-03）：这次不补企业头
                if (str_starts_with($action, OssEngineController::class.'@')
                    && $current->attributes->get('jdy2_oss_platform_cert_read') !== true) {
                    $companyId = (int) $current->attributes->get('company_id', 0);
                    $userId = (int) $current->attributes->get('user_id', 0);
                    if ($companyId > 0) {
                        $request = $request->withHeader('X-Company-Id', (string) $companyId);
                    }
                    if ($userId > 0 && ! $request->hasHeader('X-User-Id')) {
                        $request = $request->withHeader('X-User-Id', (string) $userId);
                    }
                }
            }
        } catch (\Throwable) {
            // 补头失败不能影响请求本身；下游的校验会兜住
        }

        return $request;
    }

    private static function authorityOfUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return '';
        }

        return self::authority((string) ($parts['scheme'] ?? 'http'), (string) $parts['host'], isset($parts['port']) ? (int) $parts['port'] : null);
    }

    private static function authority(string $scheme, string $host, ?int $port): string
    {
        if ($host === '') {
            return '';
        }
        $scheme = strtolower($scheme) === 'https' ? 'https' : 'http';
        $port ??= $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.strtolower($host).':'.$port;
    }
}

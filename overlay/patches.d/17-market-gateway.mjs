/**
 * 17-market-gateway.mjs —— 应用市场 MG 包对上游网关的锚点补丁（契约 product/15 MZ12、§6.1、§10-5）。
 * 由 patch-upstream.mjs 末尾的加载器按文件名顺序执行。marker 前缀 `jdy2-market: MG`，幂等。
 *
 * 动了上游哪里（全部在 newcube/backend）：
 *   bootstrap/providers.php   +1 行：注册 App\Providers\MarketBridgeServiceProvider
 *                             （/api/v1/market/* 转发、platform-info、cache-bust、InjectMarketMenus、EnforceMarketLicense、
 *                               MarketSystemAppsDecorator 都从它挂）。照 55 的写法锚在 10-gateway.mjs 插入的
 *                               Jdy2GatewayGuardServiceProvider 那一行之后；先后顺序不影响行为（顺序敏感的两件事——
 *                               闸门在 middlewarePriority 里的位置、菜单注入在 api 组里的位置——都在 app->booted() 里做）。
 *                               本包**不改** AiBridgeServiceProvider.php。
 *   routes/api.php            +2 行注释（绊线，不改行为）：EnforceMarketLicense 按路由形状识别「审批发起」
 *                             （POST approval-runtime/start，照 Jdy2ApprovalStartGuard）和「访问成员」（PUT system-apps/{id}/access-members，
 *                               席位拦截读 iam_user_ids）。上游改了这两条路由，补丁在这里失败，提醒人把闸门的 classify() 对一遍。
 *
 * ---- 绊线：apply-overlay.sh 的市场自检（脚本改动归 MD 包，这里只写清楚要查什么）----
 * 叠完 overlay、config:cache 之后在网关目录执行，输出 OK 才算挂好；否则 apply-overlay 应报错退出：
 *
 *   php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
 *     $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
 *     $r = $app->make(Illuminate\Routing\Router::class);
 *     $api = $r->getMiddlewareGroups()["api"] ?? [];
 *     $ok = in_array(App\Http\Middleware\EnforceMarketLicense::class, $api, true)
 *        && in_array(App\Http\Middleware\EnforceMarketLicense::class, $r->middlewarePriority, true)
 *        && in_array(App\Http\Middleware\InjectMarketMenus::class, $api, true) === (bool) config("jdy2_market.menu_inject", true)
 *        && $r->getRoutes()->match(Illuminate\Http\Request::create("/api/v1/market/home", "GET")) !== null;
 *     echo $ok ? "OK\n" : "MISSING\n"; exit($ok ? 0 : 1);'
 *
 * 另外建议 MD 的 selftest：不带登录打 GET /api/v1/market/platform-info 应 401；
 * 带反代头打 POST /api/v1/internal/market/cache-bust 应 404。
 */
export default function marketGatewayPatches({ newcube, path, patch }) {
  if (!newcube) return;
  const backend = path.join(newcube, 'backend');

  patch({
    file: path.join(backend, 'bootstrap/providers.php'),
    marker: 'jdy2-market: MG gateway provider',
    anchor: 'App\\Providers\\Jdy2GatewayGuardServiceProvider::class, // jdy2-audit: A gateway guard',
    insert: '\n    App\\Providers\\MarketBridgeServiceProvider::class, // jdy2-market: MG gateway provider',
  });

  patch({
    file: path.join(backend, 'routes/api.php'),
    marker: 'jdy2-market: MG approval start tripwire',
    anchor: "        Route::post('/approval-runtime/start', [ApprovalRuntimeEngineController::class, 'start']);\n",
    before: true,
    insert:
      '        // jdy2-market: MG approval start tripwire —— EnforceMarketLicense 按「POST approval-runtime/start」识别审批发起；改路由要同步 overlay\n',
  });

  patch({
    file: path.join(backend, 'routes/api.php'),
    marker: 'jdy2-market: MG access-members tripwire',
    anchor: "        Route::put('/system-apps/{systemAppId}/access-members', [SystemAppsEngineController::class, 'replaceAccessMembers'])->whereNumber('systemAppId');\n",
    before: true,
    insert:
      '        // jdy2-market: MG access-members tripwire —— EnforceMarketLicense 的席位拦截读这条路由的 iam_user_ids；改路由 / 参数名要同步 overlay\n',
  });
}

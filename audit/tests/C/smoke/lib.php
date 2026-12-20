<?php
// 冒烟脚本的公共部分：启动应用（不连真实库）、断言、计数
function boot(string $base) {
    require $base.'/vendor/autoload.php';
    $app = require $base.'/bootstrap/app.php';
    // 和真实请求同一个顺序：先建 HTTP 内核（它会把中间件组同步给路由器），再启动各 Provider
    $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
    // 脚本里直接调中间件时没有「当前请求」，response() 等辅助函数需要一个
    $app->instance('request', Illuminate\Http\Request::create('/'));
    return $app;
}
$GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok(bool $cond, string $name, $extra = null): void {
    if ($cond) { $GLOBALS['pass']++; echo "  ok   $name\n"; }
    else { $GLOBALS['fail']++; echo "  FAIL $name".($extra !== null ? ' :: '.json_encode($extra, JSON_UNESCAPED_UNICODE) : '')."\n"; }
}
function done(): void {
    echo "RESULT pass={$GLOBALS['pass']} fail={$GLOBALS['fail']}\n";
    exit($GLOBALS['fail'] > 0 ? 1 : 0);
}
function routeMiddleware($app, string $method, string $uri): array {
    $router = $app->make(Illuminate\Routing\Router::class);
    foreach ($router->getRoutes() as $r) {
        if (trim($r->uri(), '/') === $uri && in_array($method, $r->methods(), true)) {
            return $router->gatherRouteMiddleware($r);
        }
    }
    return ['<route not found>'];
}

<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\AiBridgeController;
use App\Http\Middleware\HideAiManagedSystemApps;
use App\Http\Middleware\InjectAiToolsMenu;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * AI 微服务接入（overlay 新增文件，不改上游任何已有文件；唯一的一处改动是 bootstrap/providers.php 多一行注册本类）。
 *
 * 做两件事：
 *  1. 注册 /api/v1/ai-generator/* 透传路由 → ai-service /api/v1/ai/*（鉴权、企业上下文、套餐守卫复用网关既有中间件别名）。
 *  2. 给 api 路由组追加一个响应过滤中间件：把 AI 托管的系统从「CUBE 系统设置」的可搭建列表里隐藏，
 *     AI 生成的系统只在「AI 系统设置」里管理；运行态（/system-apps/accessible、菜单）不受影响。
 *
 * 配置全部来自 .env（经 config/jdy2_bridge.php 读取再并进 atomic.*，兼容 config:cache）：
 *   ATOMIC_AI_URL=http://127.0.0.1:9213
 *   AI_INTERNAL_TOKEN=<与 ai-service 一致>
 *   AI_HIDE_MANAGED_FROM_CUBE=true
 *   AI_TOOLS_MENU_INJECT=true            （左侧栏「AI 小工具」菜单，InjectAiToolsMenu）
 */
class AiBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // config/atomic.php 是上游文件，不改它；这里把 AI 的三项补进 config 树
        // 值来自 config/jdy2_bridge.php（那里读 .env）；这里只并进 config('atomic.*')，config:cache 之后照样生效
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'ai_url' => 'http://127.0.0.1:9213',
            'ai_internal_token' => '',
            'ai_hide_managed' => true,
            // 左侧栏「AI 小工具」菜单（views/ai-tools），默认开；关掉只是不出菜单，/ai-tools 路由与 /ai-generator/tools* 接口仍在
            'ai_tools_menu_inject' => true,
        ]);

        $this->app->register(Jdy2CubeServiceProvider::class); // AI 鼠标搭建（product/37）：AI 写请求只放行四件事，逐次核对凭证
        // WebOffice 微服务（/api/v1/weboffice/* 透传）顺带在这里注册，providers.php 不再加锚点
        $this->app->register(WebOfficeBridgeServiceProvider::class);
        // 问卷微服务（/api/v1/survey/* 与 /api/v1/survey-public/* 透传 + 「问卷管理」菜单注入）同上
        $this->app->register(SurveyBridgeServiceProvider::class);
        // 企业侧「套餐中心」（/api/v1/plan-center/overview + 菜单注入）同上
        $this->app->register(PlanCenterBridgeServiceProvider::class);
        // 微信小程序能力桥（/api/v1/mp/*：小程序码 / 订阅消息 / openid 绑定）同上
        $this->app->register(MpBridgeServiceProvider::class);
        // 单据生成微服务（/api/v1/docgen/* 转发，带内部口令）同上
        $this->app->register(DocgenBridgeServiceProvider::class);
        // 自定义页面微服务（/api/v1/pages* 转发，带内部口令）同上
        $this->app->register(PageBridgeServiceProvider::class);
        $this->app->register(BillingBridgeServiceProvider::class); // 套餐钱包 D 包：/api/v1/billing/*、/api/v1/pay/notify/*、功能开关、平台计费菜单
        $this->app->register(PartnerBridgeServiceProvider::class); // 合作伙伴 I 包：/api/v1/partner/*、服务商 / 伙伴中心 / 平台伙伴菜单、每日活跃打点
        // 平台后台 M1：「平台管理」菜单分组（Jdy2PlatformMenuGrouper，booted 里插到所有平台菜单注入器外层）；放最后注册 = 最后启动
        $this->app->register(Jdy2AdminMenuServiceProvider::class);
        $this->app->register(Jdy2OpsConfigServiceProvider::class); // 平台后台 W4：/api/v1/ops/config/*、「系统设置」8 个只读页菜单
        $this->app->register(Jdy2AmapServiceProvider::class); // 高德地图：/api/v1/amap/*、/api/v1/ops/config/amap*（安全密钥只在服务端）
        $this->app->register(Jdy2ConfigChangeServiceProvider::class); // 平台后台 Y5：/api/v1/ops/config-changes*、「配置变更单」菜单
        $this->app->register(Jdy2LaunchServiceProvider::class); // 上线准备（product/32 C1）：/api/v1/ops/launch*、「上线准备」菜单
        $this->app->register(Jdy2OpsServiceProvider::class); // 平台后台 Y1：ops.perm、/api/v1/ops/{me|2fa|staff|roles|…}、「员工与角色」菜单
        $this->app->register(Jdy2SupportViewServiceProvider::class); // 平台后台 Y3：只读代查看（必须在 CustopsBridge 之前：support/* 路由先匹配）
        $this->app->register(CustopsBridgeServiceProvider::class); // 平台后台 W2：/api/v1/platform/customer-center/*、「客户中心」菜单
        $this->app->register(LogCenterBridgeServiceProvider::class); // 平台后台 X2：/api/v1/platform/logs*、/api/v1/tenant/logs*、日志中心与企业「安全」菜单
        $this->app->register(Jdy2PageAdminServiceProvider::class); // 平台后台 X5：「自定义页面」「平台模板」菜单（接口走 pages/survey 转发，守卫 page_admin）
        $this->app->register(Jdy2WebsiteMenuServiceProvider::class); // 企业官网 S3：企业端「官网」菜单（f_website + 管理员；接口由 S1 WebsiteBridge 转发）
        $this->app->register(Jdy2WebsiteAdminServiceProvider::class); // 企业官网 S5：平台「企业官网」菜单（接口由 S1 WebsiteBridge 转发 website-admin/*）
        $this->app->register(Jdy2SiteMarketMenuServiceProvider::class); // 官网上架与分销 Q5：「官网 → 主题与区块市场」「伙伴中心 → 分销中心」「平台 → 分销报表」菜单
        $this->app->register(Jdy2SiteDomainMenuServiceProvider::class); // 官网自有域名 D3：「官网 → 域名」菜单，JDY2_SITE_DOMAIN_MENU=true 才下发
        $this->app->register(Jdy2SiteDelegateServiceProvider::class); // 官网代建 Q3：/api/v1/website-delegate/{grant}/*、/api/v1/site-delegate/*（只认 SITE_DELEGATE_ENABLED）
        $this->app->register(Jdy2EnterpriseMenuServiceProvider::class); // 企业端左侧栏整理（2026-12-10）：隐藏官网、AI小工具进基础设置、改名、排序；必须最后注册
        $this->app->register(Jdy2AiAppMenuServiceProvider::class); // R1 AI 应用权限：按管理员权限配置去掉没权限的 AI / 问卷菜单（放 api 组最外层，所以排在整理器之后注册）
    }

    public function boot(): void
    {
        $this->registerRoutes();

        if ((bool) config('atomic.ai_hide_managed')) {
            Route::pushMiddlewareToGroup('api', HideAiManagedSystemApps::class);
        }
        if ((bool) config('atomic.ai_tools_menu_inject')) {
            Route::pushMiddlewareToGroup('api', InjectAiToolsMenu::class);
        }
    }

    private function registerRoutes(): void
    {
        // 与上游 routes/api.php 第 179 行那组租户业务路由同一套中间件
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
            'subscription.write.guard',
        ])->prefix('api/v1')->group(function (): void {
            // SSE 三条要边读边回，不能走通配 proxy（它会把响应体整个读完再回）
            Route::post('/ai-generator/sessions/{session}/pipeline/stream', [AiBridgeController::class, 'streamPipeline'])
                ->whereNumber('session');
            Route::get('/ai-generator/sessions/{session}/events/stream', [AiBridgeController::class, 'streamTurnEvents'])
                ->whereNumber('session');
            // AI 问数：POST 带 question 的 SSE
            Route::post('/ai-generator/insight/sessions/{session}/chat/stream', [AiBridgeController::class, 'streamInsightChat'])
                ->whereNumber('session');
            // 平台教程问答（product/guide）：POST 带 question 的 SSE
            Route::post('/ai-generator/platform-content/guide/sessions/{session}/ask/stream', [AiBridgeController::class, 'streamGuideAsk'])
                ->whereNumber('session');

            Route::any('/ai-generator/{path?}', [AiBridgeController::class, 'proxy'])->where('path', '.*');
        });
    }
}

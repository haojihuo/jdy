<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\MarketClient;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 里加应用市场的菜单（overlay 新增文件，市场 MG 包；契约 product/15 §6.1-2、§8）。
 * 写法照 InjectPartnerMenus；由 MarketBridgeServiceProvider 在全部 Provider 启动后插到 api 组里 InjectPartnerMenus 的「外层」
 * （响应阶段在它之后执行），这样「服务商」「合作伙伴中心」已经在列表里，市场才能排到它们前面 / 挂到它们下面。
 *
 *   app-market（企业端一级「应用市场」）：放在「AI 生成」组之后、「服务商」之前；子项按 menu-context 的 app_market.items
 *   partner-center_market-*：**追加**到已有的「合作伙伴中心」节点下（没有这个节点 = 不是伙伴，不建）
 *   platform-manage_market-*、platform-manage_billing-settlements：平铺进「平台管理」（只给平台企业的管理员）
 *
 * 数据来源 market `GET /internal/market/menu-context`（MarketClient，60 秒 + 24 小时旧结果）：
 *   {enabled, features:{}, app_market:{visible, items:[routeKey]}, partner_center:[routeKey], platform:[routeKey]}
 * 拿不到且没有旧结果 → 不下发任何市场菜单。委托会话不下发（MZ15：委托不能替客户买、装、退）。
 * enabled=false（MARKET_ENABLED 关）→ 企业端「应用市场」、伙伴端 market-* 都不下发，**只给平台管理员下发平台端页面**
 *   （总控 2026-12-08 定：平台先备货——上架、定价、类目在开市场之前就要能配；MD 包改）。
 * routeKey 一律过本类白名单：market 返回不认识的 key 不出现在菜单里。隐藏页（详情、结算、安装向导等）不进菜单，前端用 activeMenu 挂父菜单。
 */
class InjectMarketMenus
{
    private const PATH = 'api/v1/users/menu';

    public const TOP = 'app-market';

    public const PC = 'partner-center';

    public const SP = 'service-provider';

    public const PLATFORM = 'platform-manage';

    private const AFTER = ['ai-studio', 'ai-system', 'ai-insight', 'ai-tools'];

    private const TAIL = ['plan-center', 'platform-manage', 'user-center'];

    public const TOP_ENTRY = ['routeKey' => self::TOP, 'title' => '应用市场', 'localIcon' => 'menu-product-listing'];

    /** @var array<string, array{title: string, localIcon: string}> 企业端（§8 MF1 的非隐藏页，顺序即菜单顺序） */
    public const APP_ITEMS = [
        'app-market_home' => ['title' => '市场首页', 'localIcon' => 'menu-home'],
        'app-market_search' => ['title' => '分类与搜索', 'localIcon' => 'menu-product-listing'],
        'app-market_my-apps' => ['title' => '我的应用', 'localIcon' => 'menu-cube'],
        'app-market_orders' => ['title' => '市场订单', 'localIcon' => 'menu-package-config'],
        'app-market_after-sales' => ['title' => '售后', 'localIcon' => 'menu-message-push'],
        'app-market_services' => ['title' => '服务工单', 'localIcon' => 'menu-approval-flow'],
        'app-market_purchase-requests' => ['title' => '采购申请', 'localIcon' => 'menu-enterprise-audit'],
        'app-market_cart' => ['title' => '采购清单', 'localIcon' => 'menu-product-listing'],
        'app-market_quotes' => ['title' => '询价与报价', 'localIcon' => 'menu-customer-manage'],
        'app-market_favorites' => ['title' => '收藏与关注', 'localIcon' => 'menu-external-permission'],
    ];

    /** @var array<string, array{title: string, localIcon: string}> 伙伴端（追加到「合作伙伴中心」下） */
    public const PC_ITEMS = [
        'partner-center_market-works' => ['title' => '作品与上架', 'localIcon' => 'menu-cube'],
        'partner-center_market-products' => ['title' => '商品管理', 'localIcon' => 'menu-product-listing'],
        'partner-center_market-pricing' => ['title' => '定价助手', 'localIcon' => 'menu-package-config'],
        'partner-center_market-sales' => ['title' => '订单与结算', 'localIcon' => 'menu-data-factory'],
        'partner-center_market-quotes' => ['title' => '询价与报价', 'localIcon' => 'menu-customer-manage'],
        'partner-center_market-promotion' => ['title' => '推广位', 'localIcon' => 'menu-external-org'],
        'partner-center_market-apply' => ['title' => '申请上架资格', 'localIcon' => 'menu-enterprise-audit'],
    ];

    /** @var array<string, array{title: string, localIcon: string}> 平台端（平铺在「平台管理」下） */
    public const PLATFORM_ITEMS = [
        'platform-manage_market-products' => ['title' => '市场商品', 'localIcon' => 'menu-product-listing'],
        'platform-manage_market-reviews' => ['title' => '上架审核', 'localIcon' => 'menu-enterprise-audit'],
        'platform-manage_market-categories' => ['title' => '市场类目', 'localIcon' => 'menu-system-manage'],
        'platform-manage_market-slots' => ['title' => '坑位与专题', 'localIcon' => 'menu-home'],
        'platform-manage_market-bundles' => ['title' => '组合与补贴', 'localIcon' => 'menu-cube'],
        'platform-manage_market-price-rules' => ['title' => '定价规则', 'localIcon' => 'menu-package-config'],
        'platform-manage_market-orders' => ['title' => '市场订单与授权', 'localIcon' => 'menu-data-factory'],
        'platform-manage_market-after-sales' => ['title' => '市场售后与赔付', 'localIcon' => 'menu-message-push'],
        'platform-manage_market-feedback' => ['title' => '评价问答与举报', 'localIcon' => 'menu-message-push'],
        'platform-manage_market-search' => ['title' => '搜索运营', 'localIcon' => 'menu-external-permission'],
        'platform-manage_market-promo' => ['title' => '市场活动', 'localIcon' => 'menu-product-listing'],
        'platform-manage_market-installs' => ['title' => '安装任务与残留', 'localIcon' => 'menu-cube-dynamic-system'],
        'platform-manage_market-supervision' => ['title' => '市场伙伴监管', 'localIcon' => 'menu-admin-permission'],
        'platform-manage_market-applications' => ['title' => '上架申请与白名单', 'localIcon' => 'menu-enterprise-audit'],
        'platform-manage_market-quotes' => ['title' => '询价报价监管', 'localIcon' => 'menu-customer-manage'],
        'platform-manage_market-marketplace' => ['title' => '撮合制', 'localIcon' => 'menu-org-permission'],
        'platform-manage_market-reports' => ['title' => '市场报表', 'localIcon' => 'menu-cube-dynamic-system'],
        'platform-manage_billing-settlements' => ['title' => '伙伴结算', 'localIcon' => 'menu-data-factory'],
    ];

    /** 契约 §8 里的隐藏页：认得，但永不下发（前端路由用 activeMenu 指父菜单） */
    public const HIDDEN_KEYS = [
        'app-market_detail' => 'app-market_home',
        'app-market_topic' => 'app-market_home',
        'app-market_checkout' => 'app-market_home',
        'app-market_install' => 'app-market_my-apps',
        'app-market_upgrade' => 'app-market_my-apps',
        'app-market_work-consent' => null,
        'partner-center_market-work-editor' => 'partner-center_market-works',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0 || is_array($request->attributes->get('jdy2_delegate'))) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        $platformAdmin = BillingContext::isPlatformAdmin($request);
        $ctx = MarketClient::menuContext($companyId, $userId, BillingContext::companyRole($request), $platformAdmin);
        $data['menus'] = $this->inject($data['menus'], $ctx, $platformAdmin);
        $response->setData($data);

        return $response;
    }

    /**
     * @param  array<int, mixed>  $menus
     * @param  array<string, mixed>|null  $ctx
     * @return array<int, mixed>
     */
    public function inject(array $menus, ?array $ctx, bool $platformAdmin): array
    {
        if ($ctx === null) {
            return array_values($menus);
        }
        // 市场关着：企业端、伙伴端一律不下发（就算 market 回的 items 不空）；平台端照下发（先备货，见类注释）
        $enabled = ! empty($ctx['enabled']);

        $app = [];
        if ($enabled && isset($ctx['app_market']) && is_array($ctx['app_market']) && ! empty($ctx['app_market']['visible'])) {
            $items = isset($ctx['app_market']['items']) && is_array($ctx['app_market']['items']) ? $ctx['app_market']['items'] : ['app-market_home'];
            $app = $this->filterKeys($items, self::APP_ITEMS);
            if ($app === []) {
                $app = ['app-market_home'];
            }
        }
        $pc = $enabled && isset($ctx['partner_center']) && is_array($ctx['partner_center']) ? $this->filterKeys($ctx['partner_center'], self::PC_ITEMS) : [];
        $pf = ($platformAdmin && isset($ctx['platform']) && is_array($ctx['platform'])) ? $this->filterKeys($ctx['platform'], self::PLATFORM_ITEMS) : [];

        if ($app !== []) {
            $menus = $this->upsertTop($menus, $this->children($app, self::APP_ITEMS));
        }
        if ($pc !== []) {
            $at = $this->indexOf($menus, self::PC);
            if ($at !== null) {
                $menus[$at]['children'] = $this->append($menus[$at]['children'] ?? [], $this->children($pc, self::PC_ITEMS));
            }
        }
        if ($pf !== []) {
            $at = $this->indexOf($menus, self::PLATFORM);
            if ($at === null) {
                $at = $this->indexOf($menus, 'user-center') ?? count($menus);
                array_splice($menus, $at, 0, [['routeKey' => self::PLATFORM, 'title' => '平台管理', 'localIcon' => 'menu-platform-manage', 'children' => []]]);
            }
            $menus[$at]['children'] = $this->append($menus[$at]['children'] ?? [], $this->children($pf, self::PLATFORM_ITEMS));
        }

        return array_values($menus);
    }

    /**
     * @param  array<int, mixed>  $keys
     * @param  array<string, mixed>  $allowed
     * @return list<string>
     */
    private function filterKeys(array $keys, array $allowed): array
    {
        $want = [];
        foreach ($keys as $k) {
            if (is_string($k) && isset($allowed[$k])) {
                $want[$k] = true;
            }
        }

        return array_values(array_filter(array_keys($allowed), static fn (string $k): bool => isset($want[$k])));
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, array{title: string, localIcon: string}>  $defs
     * @return list<array<string, string>>
     */
    private function children(array $keys, array $defs): array
    {
        return array_map(static fn (string $k): array => ['routeKey' => $k] + $defs[$k], $keys);
    }

    /**
     * @param  mixed  $existing
     * @param  list<array<string, string>>  $children
     * @return list<mixed>
     */
    private function append(mixed $existing, array $children): array
    {
        $existing = is_array($existing) ? array_values($existing) : [];
        $have = [];
        foreach ($existing as $c) {
            if (is_array($c) && isset($c['routeKey'])) {
                $have[(string) $c['routeKey']] = true;
            }
        }
        foreach ($children as $c) {
            if (! isset($have[$c['routeKey']])) {
                $existing[] = $c;
            }
        }

        return $existing;
    }

    private function indexOf(array $menus, string $routeKey): ?int
    {
        foreach (array_values($menus) as $i => $m) {
            if (is_array($m) && ($m['routeKey'] ?? null) === $routeKey) {
                return $i;
            }
        }

        return null;
    }

    /**
     * 「应用市场」一级：已有（菜单模板表里来的）就补子项、统一标题；没有就插到「AI 生成」组之后、「服务商」之前，
     * 不晚于第一个收尾菜单（费用中心 / 平台管理 / 个人中心）。
     *
     * @param  array<int, mixed>  $menus
     * @param  list<array<string, string>>  $children
     * @return array<int, mixed>
     */
    private function upsertTop(array $menus, array $children): array
    {
        $menus = array_values($menus);
        $i = $this->indexOf($menus, self::TOP);
        if ($i !== null) {
            $menus[$i]['children'] = $this->append($menus[$i]['children'] ?? [], $children);
            $menus[$i]['title'] = self::TOP_ENTRY['title'];
            unset($menus[$i]['i18nKey']);

            return $menus;
        }
        $after = null;
        $tail = null;
        $sp = null;
        foreach ($menus as $idx => $m) {
            $key = is_array($m) ? ($m['routeKey'] ?? null) : null;
            if (in_array($key, self::AFTER, true)) {
                $after = $idx;
            }
            if ($tail === null && in_array($key, self::TAIL, true)) {
                $tail = $idx;
            }
            if ($sp === null && ($key === self::SP || $key === self::PC)) {
                $sp = $idx;
            }
        }
        $at = $after === null ? ($sp ?? $tail ?? count($menus)) : $after + 1;
        foreach ([$sp, $tail] as $limit) {
            if ($limit !== null && $at > $limit) {
                $at = $limit;
            }
        }
        array_splice($menus, $at, 0, [self::TOP_ENTRY + ['children' => $children]]);

        return $menus;
    }
}

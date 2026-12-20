<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 追加官网服务商上架与分销 Q5 的三个菜单项（overlay 新增文件；契约 product/29 §1 Q5、J7）：
 *
 *   website                              （S3 InjectWebsiteMenu 注入的一级「官网」）
 *     └─ website_theme-market            主题与区块市场    views/website/theme-market
 *     └─ website_delegate                服务商代建授权    views/website/delegate（Q3；SITE_DELEGATE_ENABLED）
 *   partner-center                       （InjectPartnerMenus 注入的一级「合作伙伴中心」）
 *     └─ partner-center_distribution     分销中心          views/partner-center/distribution
 *     └─ partner-center_site-projects    代建项目          views/partner-center/site-projects（Q3；SITE_DELEGATE_ENABLED）
 *     └─ partner-center_site-kit         官网素材          views/partner-center/site-kit（Q2；SITE_PARTNER_KIT_ENABLED）
 *   platform-manage                      （平台企业管理员）
 *     └─ platform-manage_distribution-report  分销报表（只读）  views/platform-manage/distribution-report
 *
 * 谁能看到：
 *   - 主题与区块市场：「官网」一级菜单已经下发（= S3 的口径：企业管理员 + f_website）且 JDY2_SITE_MARKET_MENU 不为 false；
 *     不另判套餐，不新建「官网」一级（没有官网菜单的人不该看到）；
 *   - 分销中心：「合作伙伴中心」已经下发（= partner-service menu-context 说是有效伙伴）且 MARKET_DISTRIBUTION_ENABLED；
 *   - 分销报表：平台企业管理员（BillingContext::isPlatformAdmin）且 MARKET_DISTRIBUTION_ENABLED。
 * 接口权限各服务自己判（site-service site.tenant、partner-service、market admin 的 PLATFORM_ONLY），菜单只是入口。
 *
 * 挂载位置（Jdy2SiteMarketMenuServiceProvider::place）：InjectPartnerMenus 外层一格（它先建「合作伙伴中心」，本类再补子项），
 * 仍在 Jdy2PlatformMenuGrouper 内层（先注入、后分组）；InjectWebsiteMenu 追加在最内层，响应阶段最先执行。幂等：已有就不再加。
 */
class InjectSiteMarketMenu
{
    private const PATH = 'api/v1/users/menu';

    public const MARKET = ['routeKey' => 'website_theme-market', 'title' => '主题与区块市场', 'localIcon' => 'menu-website'];

    public const DISTRIBUTION = ['routeKey' => 'partner-center_distribution', 'title' => '分销中心', 'localIcon' => 'menu-product-listing'];

    public const REPORT = ['routeKey' => 'platform-manage_distribution-report', 'title' => '分销报表', 'localIcon' => 'menu-data-factory'];

    /** 平台端白名单（Jdy2PlatformMenuGrouperTest 守护：必须在 jdy2_platform_menu.php 登记） */
    public const DELEGATE = ['routeKey' => 'website_delegate', 'title' => '服务商代建授权', 'localIcon' => 'menu-website'];

    public const SITE_PROJECTS = ['routeKey' => 'partner-center_site-projects', 'title' => '代建项目', 'localIcon' => 'menu-website'];

    public const SITE_KIT = ['routeKey' => 'partner-center_site-kit', 'title' => '官网素材', 'localIcon' => 'menu-website'];

    public const PLATFORM_ITEMS = [self::REPORT['routeKey'] => self::REPORT];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        if ((int) $request->attributes->get('company_id', 0) <= 0) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        $data['menus'] = $this->inject($data['menus'], $request);
        $response->setData($data);

        return $response;
    }

    /**
     * @param  array<int, mixed>  $menus
     * @return array<int, mixed>
     */
    public function inject(array $menus, Request $request): array
    {
        $menus = array_values($menus);
        $dist = (bool) config('jdy2_site_market_menu.distribution', true);

        if ((bool) config('jdy2_site_market_menu.market', true)) {
            $menus = $this->addChild($menus, 'website', self::MARKET);
        }
        if ($dist) {
            $menus = $this->addChild($menus, 'partner-center', self::DISTRIBUTION);
        }
        // Q3 官网代建：企业端挂「官网」下（= 企业管理员 + f_website），伙伴端挂「合作伙伴中心」下
        if ((bool) config('jdy2_site_market_menu.delegate', true)) {
            $menus = $this->addChild($menus, 'website', self::DELEGATE);
            $menus = $this->addChild($menus, 'partner-center', self::SITE_PROJECTS);
        }
        // Q2 官网素材工作台：伙伴中心下
        if ((bool) config('jdy2_site_market_menu.site_kit', true)) {
            $menus = $this->addChild($menus, 'partner-center', self::SITE_KIT);
        }
        if ($dist && BillingContext::isPlatformAdmin($request)) {
            if ($this->indexOf($menus, 'platform-manage') === null) {
                $parent = ['routeKey' => 'platform-manage', 'title' => '平台管理', 'localIcon' => 'menu-platform-manage', 'children' => []];
                array_splice($menus, $this->indexOf($menus, 'user-center') ?? count($menus), 0, [$parent]);
            }
            $menus = $this->addChild($menus, 'platform-manage', self::REPORT);
        }

        return array_values($menus);
    }

    /**
     * 只往已有的一级菜单里补子项（没有这个一级就什么都不做）；已有同名子项不重复。
     *
     * @param  array<int, mixed>  $menus
     * @param  array<string, string>  $child
     * @return array<int, mixed>
     */
    private function addChild(array $menus, string $parent, array $child): array
    {
        $i = $this->indexOf($menus, $parent);
        if ($i === null || ! is_array($menus[$i])) {
            return $menus;
        }
        $children = isset($menus[$i]['children']) && is_array($menus[$i]['children']) ? $menus[$i]['children'] : [];
        foreach ($children as $c) {
            if (is_array($c) && ($c['routeKey'] ?? null) === $child['routeKey']) {
                return $menus;
            }
        }
        $children[] = $child;
        $menus[$i]['children'] = array_values($children);

        return $menus;
    }

    private function indexOf(array $menus, string $routeKey): ?int
    {
        foreach ($menus as $i => $m) {
            if (is_array($m) && ($m['routeKey'] ?? null) === $routeKey) {
                return $i;
            }
        }

        return null;
    }
}

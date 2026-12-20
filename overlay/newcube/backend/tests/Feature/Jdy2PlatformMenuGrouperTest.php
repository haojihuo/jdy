<?php

namespace Tests\Feature;

use App\Http\Middleware\InjectBillingPlatformMenu;
use App\Http\Middleware\InjectMarketMenus;
use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\Jdy2DelegationGuard;
use App\Http\Middleware\Jdy2DelegationMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Providers\Jdy2AdminMenuServiceProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * 平台后台 M1：「平台管理」菜单分组（overlay 新增文件；方案 product/admin-plan/A1 §4.3）。
 *  ① 分组：组序、组内顺序、未登记 key 落「其他」、空组不下发、幂等、开关关闭原样返回、不增删页面、委托会话仍为空；
 *  ② 守护：各平台菜单注入器白名单 + AI 配置 + 上游模板里的每个平台 key 都在分组表里登记；
 *  ③ 顺序：真实 app 的 api 组里 Jdy2DelegationMenu 在 Grouper 外层，Grouper 在全部平台菜单注入器外层。
 *
 * 跑法（网关目录下）：php vendor/bin/phpunit tests/Feature/Jdy2PlatformMenuGrouperTest.php。不连库、不发 HTTP。
 */
class Jdy2PlatformMenuGrouperTest extends TestCase
{
    /** 上游菜单模板（PlatformMenuTemplateSeeder）里的平台页，外加只在前端的 contract-list */
    private const UPSTREAM_KEYS = [
        'platform-manage_package-config',
        'platform-manage_customer-manage',
        'platform-manage_contract-list',
        'platform-manage_enterprise-audit',
        'platform-manage_product-listing',
        'platform-manage_push-message-manage',
    ];

    /** AI 项的出厂值（config/jdy2_guard.php 的 JDY2_GW_MENU_PLATFORM_AI 缺省） */
    private const AI_KEYS = ['platform-manage_ai-models', 'platform-manage_ai-rules'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['jdy2_platform_menu.enabled' => true]);
    }

    // ------------------------------------------------------------------ 工具

    private static function leaf(string $key): array
    {
        return ['routeKey' => $key, 'title' => $key, 'localIcon' => 'menu-default'];
    }

    /** 按线上注入顺序（上游模板 → AI → 计费 → 伙伴 → 市场）造一份平铺菜单 */
    private function flatMenus(array $platformKeys): array
    {
        return [
            ['routeKey' => 'home', 'title' => '首页'],
            ['routeKey' => 'platform-manage', 'title' => '平台管理', 'localIcon' => 'menu-platform-manage',
                'children' => array_map(fn ($k) => self::leaf($k), $platformKeys)],
            ['routeKey' => 'user-center', 'title' => '个人中心', 'children' => [['routeKey' => 'user-center_profile']]],
        ];
    }

    /** @return list<string> 当前线上平台超管能看到的 39 项，按中间件追加顺序 */
    private function liveOrder(): array
    {
        $keys = self::AI_KEYS;
        foreach (InjectBillingPlatformMenu::ITEMS as $it) {
            $keys[] = $it['routeKey'];
        }
        foreach (array_keys(InjectPartnerMenus::PLATFORM_ITEMS) as $k) {
            if (! in_array($k, ['platform-manage_partner-delegations', 'platform-manage_partner-promo-templates', 'platform-manage_partner-referral'], true)) {
                $keys[] = $k;
            }
        }
        foreach (array_keys(InjectMarketMenus::PLATFORM_ITEMS) as $k) {
            if (! in_array($k, ['platform-manage_market-applications', 'platform-manage_market-quotes'], true)) {
                $keys[] = $k;
            }
        }

        return $keys;
    }

    private function run_(array $menus, string $path = '/api/v1/users/menu', int $status = 200, ?array $delegate = null): array
    {
        $request = Request::create($path, 'GET');
        $request->attributes->set('company_id', 1);
        $request->attributes->set('user_id', 5);
        $grouper = fn ($r) => (new Jdy2PlatformMenuGrouper)->handle($r, fn () => new JsonResponse(['menus' => $menus], $status));
        if ($delegate !== null) {
            $request->attributes->set(Jdy2DelegationGuard::ATTR, $delegate);
            $resp = (new Jdy2DelegationMenu)->handle($request, $grouper);
        } else {
            $resp = $grouper($request);
        }

        return json_decode((string) $resp->getContent(), true)['menus'] ?? [];
    }

    private static function platform(array $menus): ?array
    {
        foreach ($menus as $m) {
            if (($m['routeKey'] ?? null) === 'platform-manage') {
                return $m;
            }
        }

        return null;
    }

    /** @return list<string> 分组节点的 key */
    private static function groupKeys(array $menus): array
    {
        return array_map(fn ($g) => $g['routeKey'], self::platform($menus)['children'] ?? []);
    }

    /** @return list<string> 所有页面（分组节点以下，含页面自己的 children）的 key，按出现顺序 */
    private static function leafKeys(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $k = $n['routeKey'] ?? '';
            if (str_starts_with($k, Jdy2PlatformMenuGrouper::GROUP_PREFIX)) {
                $out = array_merge($out, self::leafKeys($n['children'] ?? []));

                continue;
            }
            $out[] = $k;
            $out = array_merge($out, self::leafKeys($n['children'] ?? []));
        }

        return $out;
    }

    private static function childrenOf(array $menus, string $groupKey): array
    {
        foreach (self::platform($menus)['children'] ?? [] as $g) {
            if ($g['routeKey'] === $groupKey) {
                return array_map(fn ($c) => $c['routeKey'], $g['children']);
            }
        }

        return [];
    }

    /** @return list<string> 分组表登记的全部 key */
    private static function registered(): array
    {
        $out = [];
        foreach ((array) config('jdy2_platform_menu.groups') as $g) {
            foreach ((array) $g['items'] as $k) {
                $out[] = $k;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ ① 分组

    public function test_live_menu_grouped_in_table_order(): void
    {
        $out = $this->run_($this->flatMenus($this->liveOrder()));

        $this->assertSame([
            'platform-manage_g-billing',
            'platform-manage_g-finance',
            'platform-manage_g-partner',
            'platform-manage_g-promo',
            'platform-manage_g-market',
            'platform-manage_g-ai',
        ], self::groupKeys($out), '线上 39 项：企业客户 / 消息与内容（上游项没开）、日志、系统设置都是空组，不下发；没有「其他」');

        $this->assertSame(['platform-manage_billing-plans', 'platform-manage_billing-meters', 'platform-manage_billing-companies'],
            self::childrenOf($out, 'platform-manage_g-billing'));
        $this->assertSame(['platform-manage_billing-finance', 'platform-manage_billing-settlements', 'platform-manage_billing-reports'],
            self::childrenOf($out, 'platform-manage_g-finance'), '伙伴结算来自市场注入器，跨来源也按表排');
        $this->assertSame([
            'platform-manage_partner-reviews', 'platform-manage_partner-flows', 'platform-manage_partner-conditions', 'platform-manage_partner-roles',
            'platform-manage_partner-tiers', 'platform-manage_partner-tier-assign',
            'platform-manage_partner-list', 'platform-manage_partner-directory',
            'platform-manage_partner-leads', 'platform-manage_partner-coop', 'platform-manage_partner-sandbox-residuals',
            'platform-manage_partner-score', 'platform-manage_partner-complaints',
            'platform-manage_partner-reports',
        ], self::childrenOf($out, 'platform-manage_g-partner'));
        $this->assertSame(['platform-manage_partner-commission'], self::childrenOf($out, 'platform-manage_g-promo'));
        $this->assertSame('platform-manage_market-products', self::childrenOf($out, 'platform-manage_g-market')[0]);
        $this->assertSame('platform-manage_market-reports', array_slice(self::childrenOf($out, 'platform-manage_g-market'), -1)[0]);
        $this->assertCount(15, self::childrenOf($out, 'platform-manage_g-market'));
        $this->assertSame(self::AI_KEYS, self::childrenOf($out, 'platform-manage_g-ai'));

        // 分组节点形状：routeKey / title / localIcon / children
        $g = self::platform($out)['children'][0];
        $this->assertSame('套餐与计费', $g['title']);
        $this->assertSame('menu-package-config', $g['localIcon']);

        // 其它顶层菜单原样
        $this->assertSame(['home', 'platform-manage', 'user-center'], array_column($out, 'routeKey'));
        $this->assertSame([['routeKey' => 'user-center_profile']], $out[2]['children']);
    }

    public function test_all_groups_when_everything_on(): void
    {
        $all = array_merge(self::UPSTREAM_KEYS, $this->liveOrder(), [
            'platform-manage_partner-delegations', 'platform-manage_partner-promo-templates', 'platform-manage_partner-referral',
            'platform-manage_market-applications', 'platform-manage_market-quotes',
        ]);
        shuffle($all);
        $out = $this->run_($this->flatMenus($all));

        $this->assertSame([
            'platform-manage_g-customer', 'platform-manage_g-billing', 'platform-manage_g-finance', 'platform-manage_g-partner',
            'platform-manage_g-promo', 'platform-manage_g-market', 'platform-manage_g-ai', 'platform-manage_g-content',
        ], self::groupKeys($out));
        $this->assertSame(['platform-manage_customer-manage', 'platform-manage_contract-list', 'platform-manage_enterprise-audit'],
            self::childrenOf($out, 'platform-manage_g-customer'));
        $this->assertSame(['platform-manage_partner-promo-templates', 'platform-manage_partner-referral', 'platform-manage_partner-commission'],
            self::childrenOf($out, 'platform-manage_g-promo'));
        $this->assertSame(['platform-manage_push-message-manage'], self::childrenOf($out, 'platform-manage_g-content'));
        $this->assertSame('platform-manage_package-config', array_slice(self::childrenOf($out, 'platform-manage_g-billing'), -1)[0]);

        // 不增删：页面集合与输入完全一致
        $leaves = self::leafKeys(self::platform($out)['children']);
        $this->assertEqualsCanonicalizing($all, $leaves);
        // 每个组内顺序 = 表里的顺序
        $table = self::registered();
        foreach (self::platform($out)['children'] as $g) {
            $pos = array_map(fn ($c) => array_search($c['routeKey'], $table, true), $g['children']);
            $sorted = $pos;
            sort($sorted);
            $this->assertSame($sorted, $pos, $g['routeKey'].' 组内顺序应与分组表一致');
        }
    }

    public function test_unknown_keys_fall_into_other_in_original_order(): void
    {
        $menus = $this->flatMenus(['platform-manage_zz-new', 'platform-manage_billing-plans', 'platform-manage_aa-new']);
        $menus[1]['children'][] = ['title' => '没有 routeKey'];
        $out = $this->run_($menus);
        // 第 4 项缺 routeKey，也不能丢，落「其他」
        $this->assertSame(['platform-manage_g-billing', 'platform-manage_g-other'], self::groupKeys($out));
        $other = self::platform($out)['children'][1];
        $this->assertSame('其他', $other['title']);
        $this->assertSame(['platform-manage_zz-new', 'platform-manage_aa-new'], array_slice(array_column($other['children'], 'routeKey'), 0, 2));
        $this->assertCount(3, $other['children']);
    }

    public function test_odd_nodes_do_not_break(): void
    {
        // 非数组节点（null、字符串）不抛错，原样落「其他」
        $menus = [['routeKey' => 'platform-manage', 'children' => [null, 'x', ['routeKey' => 'platform-manage_ai-models']]]];
        $out = Jdy2PlatformMenuGrouper::group($menus, (array) config('jdy2_platform_menu'));
        $this->assertSame(['platform-manage_g-ai', 'platform-manage_g-other'], self::groupKeys($out));
        $this->assertSame([null, 'x'], self::platform($out)['children'][1]['children']);
    }

    public function test_idempotent_on_grouped_input(): void
    {
        $conf = (array) config('jdy2_platform_menu');
        $once = Jdy2PlatformMenuGrouper::group($this->flatMenus(array_merge(self::UPSTREAM_KEYS, $this->liveOrder(), ['platform-manage_x-new'])), $conf);
        $twice = Jdy2PlatformMenuGrouper::group($once, $conf);
        $this->assertSame($once, $twice);

        // 有人（比如以后某个注入器）往已分组的菜单尾部又平铺追加了一项：再跑一次会归进对应组
        $p = array_search('platform-manage', array_column($once, 'routeKey'), true);
        $once[$p]['children'][] = self::leaf('platform-manage_partner-delegations');
        $again = Jdy2PlatformMenuGrouper::group($once, $conf);
        $this->assertContains('platform-manage_partner-delegations', self::childrenOf($again, 'platform-manage_g-partner'));
        $this->assertSame(self::groupKeys($twice), self::groupKeys($again));
    }

    public function test_page_with_own_children_kept_intact(): void
    {
        $menus = $this->flatMenus([]);
        $menus[1]['children'] = [
            ['routeKey' => 'platform-manage_customer-manage', 'title' => '客户管理', 'children' => [['routeKey' => 'platform-manage_contract-list']]],
            self::leaf('platform-manage_enterprise-audit'),
        ];
        $out = $this->run_($menus);
        $g = self::platform($out)['children'][0];
        $this->assertSame('platform-manage_g-customer', $g['routeKey']);
        $this->assertSame([['routeKey' => 'platform-manage_contract-list']], $g['children'][0]['children']);
    }

    public function test_disabled_returns_unchanged(): void
    {
        config(['jdy2_platform_menu.enabled' => false]);
        $menus = $this->flatMenus($this->liveOrder());
        $this->assertSame($menus, $this->run_($menus));
    }

    public function test_other_paths_and_errors_untouched(): void
    {
        $menus = $this->flatMenus($this->liveOrder());
        $this->assertSame($menus, $this->run_($menus, '/api/v1/users/menus'));
        $this->assertSame($menus, $this->run_($menus, '/api/v1/users/menu', 500));
        // 没有平台管理 / 平台管理没有子项：原样
        $plain = [['routeKey' => 'home'], ['routeKey' => 'platform-manage', 'children' => []]];
        $this->assertSame($plain, $this->run_($plain));
    }

    public function test_delegation_session_still_has_no_platform_manage(): void
    {
        $out = $this->run_($this->flatMenus($this->liveOrder()), delegate: ['delegation_id' => 9, 'mode' => 'operate', 'scopes' => []]);
        $this->assertNull(self::platform($out));
        $this->assertSame(['home'], array_column($out, 'routeKey'));
    }

    // ------------------------------------------------------------------ ② 守护

    public function test_guard_every_known_platform_key_is_registered(): void
    {
        $known = self::UPSTREAM_KEYS;
        foreach ((array) config('jdy2_guard.menu_platform_ai', []) as $k) {
            $known[] = (string) $k;
        }
        $known = array_merge($known, self::AI_KEYS);
        foreach (InjectBillingPlatformMenu::ITEMS as $it) {
            $known[] = $it['routeKey'];
        }
        foreach (array_keys(InjectPartnerMenus::PLATFORM_ITEMS) as $k) {
            $known[] = $k;
        }
        foreach (array_keys(InjectMarketMenus::PLATFORM_ITEMS) as $k) {
            $known[] = $k;
        }

        $missing = array_values(array_diff(array_unique($known), self::registered()));
        $this->assertSame([], $missing, '这些平台菜单 key 没在 config/jdy2_platform_menu.php 的分组表里登记（会落进「其他」）');
    }

    public function test_guard_table_is_well_formed(): void
    {
        $conf = (array) config('jdy2_platform_menu');
        $this->assertSame('platform-manage', $conf['parent']);
        $groupKeys = array_column($conf['groups'], 'key');
        $this->assertSame([
            'platform-manage_g-customer', 'platform-manage_g-billing', 'platform-manage_g-finance', 'platform-manage_g-partner',
            'platform-manage_g-promo', 'platform-manage_g-market', 'platform-manage_g-ai', 'platform-manage_g-content',
            'platform-manage_g-audit', 'platform-manage_g-system',
        ], $groupKeys, '10 个分组，顺序同方案 A1 §3');
        $this->assertSame('platform-manage_g-other', $conf['fallback']['key']);
        foreach ($conf['groups'] as $g) {
            $this->assertNotSame('', (string) $g['title']);
            $this->assertNotSame('', (string) $g['localIcon']);
        }
        $all = self::registered();
        $this->assertSame(array_values(array_unique($all)), $all, '同一个 key 只能登记在一个组里一次');
        foreach ($all as $k) {
            $this->assertStringStartsWith('platform-manage_', $k);
            $this->assertStringStartsNotWith(Jdy2PlatformMenuGrouper::GROUP_PREFIX, $k);
        }
    }

    // ------------------------------------------------------------------ ③ 顺序

    public function test_middleware_order_on_real_app(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $api = array_values($router->getMiddlewareGroups()['api'] ?? []);

        $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
        $this->assertNotFalse($g, 'Grouper 应已挂进 api 组');
        $this->assertSame(1, count(array_keys($api, Jdy2PlatformMenuGrouper::class, true)), 'Grouper 只挂一次');

        $d = array_search(Jdy2DelegationMenu::class, $api, true);
        $this->assertNotFalse($d);
        $this->assertLessThan($g, $d, 'Jdy2DelegationMenu 必须在 Grouper 外层（委托裁剪最后执行）');

        $present = 0;
        foreach (Jdy2AdminMenuServiceProvider::INNER as $cls) {
            $i = array_search($cls, $api, true);
            if ($i === false) {
                continue;
            }
            $present++;
            $this->assertGreaterThan($g, $i, class_basename($cls).' 必须在 Grouper 内层（先注入、后分组）');
        }
        $this->assertGreaterThanOrEqual(4, $present, '测试环境里平台菜单注入器应都已挂上');
    }

    public function test_place_is_repeatable(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        Jdy2AdminMenuServiceProvider::place($router);
        Jdy2AdminMenuServiceProvider::place($router);
        $api = array_values($router->getMiddlewareGroups()['api']);
        $this->assertCount(1, array_keys($api, Jdy2PlatformMenuGrouper::class, true));
        $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
        $this->assertLessThan(array_search(InjectMarketMenus::class, $api, true), $g);
        $this->assertLessThan(array_search(InjectPartnerMenus::class, $api, true), $g);
    }
}

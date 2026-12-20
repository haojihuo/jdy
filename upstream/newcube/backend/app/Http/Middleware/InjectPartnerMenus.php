<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\BillingContext;
use App\Support\Jdy2\PartnerClient;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 往 GET /api/v1/users/menu 里加合作伙伴的三段菜单（overlay 新增文件，合作伙伴 I 包；契约 product/13 §6.2、§8、Z15；
 * 设计 product/partner-design/P6 B.4）。由 PartnerBridgeServiceProvider 挂到 api 组最外层。写法照 InjectBillingPlatformMenu。
 *
 *   service-provider（一级「服务商」，放在「AI 生成」那几项之后）
 *     ├─ service-provider_directory      服务商名录        全员（partner-service 不可用时也下发这一项）
 *     ├─ service-provider_cooperations   我的服务商与合作
 *     ├─ service-provider_delegations    委托与验收        委托开关关着时不下发
 *     └─ service-provider_feedback       我的评价与投诉
 *   partner-center（一级「合作伙伴中心」，紧跟在「服务商」后面）：子项完全按 menu-context 的 partner_center.items
 *   platform-manage（平台企业的管理员）：platform-manage_partner-* 平铺，按 menu-context 的 platform
 *
 * 数据来源 partner-service `GET /internal/partner/menu-context`（PartnerClient，缓存 60 秒，挂了用 24 小时内的旧结果）：
 *   {service_provider: bool, partner_center: {visible, items: [routeKey]}, platform: [routeKey], service_provider_items?: [routeKey]}
 * 拿不到（没配置 / 挂了且没有旧结果）：契约 §6.2 —— 只下发企业端「服务商 → 名录」，伙伴中心、平台伙伴菜单都不下发（fail-closed）。
 * routeKey 一律过本类的白名单：partner-service 返回不认识的 key 不会出现在菜单里（前端也会清洗，双保险）。
 *
 * 不下发的路由：partner-join（申请页）、delegate-enter（委托进入）、各「隐藏详情页」（service-provider_profile、
 * service-provider_delegation-review）—— 前端路由不设 requiresServerMenu，或用 activeMenu 指到已下发的父页面。
 * 不带 i18nKey：前端在没有 i18nKey 时显示 title。
 */
class InjectPartnerMenus
{
    private const PATH = 'api/v1/users/menu';

    public const SP = 'service-provider';

    public const PC = 'partner-center';

    public const PLATFORM = 'platform-manage';

    /** 「AI 生成」这一组的 routeKey：「服务商」排在其中最后一个出现的后面 */
    private const AFTER = ['ai-studio', 'ai-system', 'ai-insight', 'ai-tools'];

    /** 收尾菜单：「服务商」「合作伙伴中心」不能排到它们后面 */
    private const TAIL = ['plan-center', 'platform-manage', 'user-center'];

    public const SP_ENTRY = ['routeKey' => self::SP, 'title' => '服务商', 'localIcon' => 'menu-external-org'];

    public const PC_ENTRY = ['routeKey' => self::PC, 'title' => '合作伙伴中心', 'localIcon' => 'menu-customer-manage'];

    /** @var array<string, array{title: string, localIcon: string}> 企业端子菜单（顺序即菜单顺序） */
    public const SP_ITEMS = [
        'service-provider_directory' => ['title' => '服务商名录', 'localIcon' => 'menu-external-org'],
        'service-provider_cooperations' => ['title' => '我的服务商与合作', 'localIcon' => 'menu-org-permission'],
        'service-provider_delegations' => ['title' => '委托与验收', 'localIcon' => 'menu-approval-flow'],
        'service-provider_feedback' => ['title' => '我的评价与投诉', 'localIcon' => 'menu-message-push'],
    ];

    /** @var array<string, array{title: string, localIcon: string}> 伙伴端子菜单 */
    public const PC_ITEMS = [
        'partner-center_overview' => ['title' => '伙伴概览', 'localIcon' => 'menu-home'],
        'partner-center_profile' => ['title' => '资料与主页', 'localIcon' => 'menu-basic-settings'],
        // 服务商体系 V2（N1）：伙伴身份免费，「预存款与保证金」下线
        'partner-center_memberships' => ['title' => '我的合作身份', 'localIcon' => 'menu-package-config'],
        'partner-center_customers' => ['title' => '合作与客户', 'localIcon' => 'menu-customer-manage'],
        'partner-center_pool' => ['title' => '公海池与线索', 'localIcon' => 'menu-external-permission'],
        'partner-center_delegations' => ['title' => '委托工作台', 'localIcon' => 'menu-cube'],
        'partner-center_score' => ['title' => '我的评分', 'localIcon' => 'menu-data-factory'],
        // PV 服务商推广（推广视频 + 邀请码）：是否下发由 menu-context 决定（PARTNER_PROMO_VIDEO_ENABLED + 有效会员）
        'partner-center_promo' => ['title' => '推广', 'localIcon' => 'menu-message-push'],
        // N2 推广收益（佣金明细 / 月度账单 / 提现）：是否下发由 menu-context 决定（PARTNER_COMMISSION_ENABLED + 伙伴超管 / 事务管理员 / 财务）
        'partner-center_earnings' => ['title' => '推广收益', 'localIcon' => 'menu-product-listing'],
        'partner-center_team' => ['title' => '团队分工', 'localIcon' => 'menu-internal-org'],
    ];

    /** @var array<string, array{title: string, localIcon: string}> 平台端（平铺在「平台管理」下，契约 Z15） */
    public const PLATFORM_ITEMS = [
        'platform-manage_partner-list' => ['title' => '伙伴列表', 'localIcon' => 'menu-customer-manage'],
        'platform-manage_partner-reviews' => ['title' => '伙伴申请审核', 'localIcon' => 'menu-enterprise-audit'],
        'platform-manage_partner-roles' => ['title' => '伙伴角色与资质', 'localIcon' => 'menu-admin-permission'],
        // 服务商体系 V2（N1）：「伙伴套餐」「钱包类型」下线，换成合作等级配置与手工指定等级
        'platform-manage_partner-tiers' => ['title' => '合作等级与分成规则', 'localIcon' => 'menu-package-config'],
        'platform-manage_partner-tier-assign' => ['title' => '手工指定等级', 'localIcon' => 'menu-admin-permission'],
        'platform-manage_partner-conditions' => ['title' => '伙伴门槛条件', 'localIcon' => 'menu-system-manage'],
        'platform-manage_partner-flows' => ['title' => '伙伴入驻流程', 'localIcon' => 'menu-approval-flow'],
        'platform-manage_partner-directory' => ['title' => '名录与推广位', 'localIcon' => 'menu-external-org'],
        'platform-manage_partner-leads' => ['title' => '公海与新客线索', 'localIcon' => 'menu-external-permission'],
        'platform-manage_partner-coop' => ['title' => '合作与对话监管', 'localIcon' => 'menu-org-permission'],
        'platform-manage_partner-delegations' => ['title' => '委托监管', 'localIcon' => 'menu-cube'],
        // 委托第二批 W1：沙箱残留清理队列（重试 / 关闭都要两人确认）；放在委托监管旁边，不受委托开关控制（第一批遗留的残留也要能处理）
        'platform-manage_partner-sandbox-residuals' => ['title' => '沙箱残留清理', 'localIcon' => 'menu-cube'],
        'platform-manage_partner-score' => ['title' => '评分与处罚规则', 'localIcon' => 'menu-data-factory'],
        'platform-manage_partner-complaints' => ['title' => '投诉申诉与违约', 'localIcon' => 'menu-message-push'],
        'platform-manage_partner-reports' => ['title' => '伙伴报表', 'localIcon' => 'menu-cube-dynamic-system'],
        // PV 推广模板（帧印模板中心）：是否下发由 menu-context 的 platform 决定（开关关着不给）
        'platform-manage_partner-promo-templates' => ['title' => '推广模板', 'localIcon' => 'menu-message-push'],
        // PR 推荐归属（邀请码绑定的治理页）：同样由 menu-context 的 platform 决定
        'platform-manage_partner-referral' => ['title' => '推荐归属', 'localIcon' => 'menu-customer-manage'],
        // N2 推广佣金（佣金明细 / 月度账单双审 / 合作等级分成规则）：同样由 menu-context 的 platform 决定
        'platform-manage_partner-commission' => ['title' => '推广佣金', 'localIcon' => 'menu-data-factory'],
    ];

    /**
     * 契约 §8 里不进菜单的 routeKey：认得，但永远不下发（前端路由不加 requiresServerMenu；详情页用 activeMenu 挂父菜单）。
     * partner-service 的 menu-context 会在 service_provider_items 里带前两个，这里吞掉。
     */
    public const HIDDEN_KEYS = [
        'service-provider_profile' => 'service-provider_directory',
        'service-provider_delegation-review' => 'service-provider_delegations',
        'partner-join' => null,
        'delegate-enter' => null,
    ];

    /** 委托开关关着时不下发的 routeKey（契约 §7：PARTNER_DELEGATION_ENABLED=false 时菜单不下发委托页） */
    public const DELEGATION_KEYS = [
        'service-provider_delegation-review',
        'service-provider_delegations',
        'partner-center_delegations',
        'platform-manage_partner-delegations',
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
        if ($companyId <= 0 || $userId <= 0) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }

        $ctx = PartnerClient::menuContext($companyId, $userId, BillingContext::companyRole($request), BillingContext::isPlatformAdmin($request));
        $data['menus'] = $this->inject($data['menus'], $ctx, $request);
        $response->setData($data);

        return $response;
    }

    /**
     * @param  array<int, mixed>  $menus
     * @param  array<string, mixed>|null  $ctx
     * @return array<int, mixed>
     */
    public function inject(array $menus, ?array $ctx, Request $request): array
    {
        $delegation = (bool) config('atomic.partner_delegation_enabled', false);

        // ---- 企业端「服务商」
        if ($ctx === null) {
            $sp = ['service-provider_directory'];   // 契约 §6.2 降级：只给名录
        } elseif (! empty($ctx['service_provider'])) {
            $sp = isset($ctx['service_provider_items']) && is_array($ctx['service_provider_items'])
                ? $ctx['service_provider_items']
                : $this->defaultSpItems($request);
        } else {
            $sp = [];
        }
        $sp = $this->filterKeys($sp, self::SP_ITEMS, $delegation);

        // ---- 伙伴端「合作伙伴中心」
        $pc = [];
        if ($ctx !== null && isset($ctx['partner_center']) && is_array($ctx['partner_center']) && ! empty($ctx['partner_center']['visible'])) {
            $items = isset($ctx['partner_center']['items']) && is_array($ctx['partner_center']['items']) ? $ctx['partner_center']['items'] : [];
            $pc = $this->filterKeys($items, self::PC_ITEMS, $delegation);
            if ($pc === []) {
                $pc = ['partner-center_overview'];   // 可见但没给子项：至少有概览，不然一级菜单点不进去
            }
        }

        // ---- 平台端
        $pf = [];
        if ($ctx !== null && BillingContext::isPlatformAdmin($request)) {
            $list = isset($ctx['platform']) && is_array($ctx['platform']) ? $ctx['platform'] : array_keys(self::PLATFORM_ITEMS);
            $pf = $this->filterKeys($list, self::PLATFORM_ITEMS, $delegation);
        }

        if ($sp !== []) {
            $menus = $this->upsertTop($menus, self::SP_ENTRY, $this->children($sp, self::SP_ITEMS), $this->spPosition($menus));
        }
        if ($pc !== []) {
            $at = $this->indexOf($menus, self::SP);
            $menus = $this->upsertTop($menus, self::PC_ENTRY, $this->children($pc, self::PC_ITEMS), $at === null ? $this->spPosition($menus) : $at + 1);
        }
        if ($pf !== []) {
            $menus = $this->injectPlatform($menus, $this->children($pf, self::PLATFORM_ITEMS));
        }

        return array_values($menus);
    }

    /**
     * menu-context 没给企业端子项时网关自己裁（P6 B.4.1）：名录、评价全员；合作要管理员以上；委托只给超管。
     *
     * @return list<string>
     */
    private function defaultSpItems(Request $request): array
    {
        $role = BillingContext::companyRole($request);
        $out = ['service-provider_directory'];
        if (in_array($role, [BillingContext::ROLE_SUPER_ADMIN, BillingContext::ROLE_ADMIN], true)) {
            $out[] = 'service-provider_cooperations';
        }
        if ($role === BillingContext::ROLE_SUPER_ADMIN) {
            $out[] = 'service-provider_delegations';
        }
        $out[] = 'service-provider_feedback';

        return $out;
    }

    /**
     * 白名单过滤 + 按白名单顺序排 + 去重 + 委托开关。
     *
     * @param  array<int, mixed>  $keys
     * @param  array<string, mixed>  $allowed
     * @return list<string>
     */
    private function filterKeys(array $keys, array $allowed, bool $delegation): array
    {
        $want = [];
        foreach ($keys as $k) {
            if (is_string($k) && isset($allowed[$k]) && ($delegation || ! in_array($k, self::DELEGATION_KEYS, true))) {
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

    /** 「服务商」的位置：「AI 生成」组最后一项之后；但不能晚于第一个收尾菜单（费用中心 / 平台管理 / 个人中心）；都没有就放最后 */
    private function spPosition(array $menus): int
    {
        $after = null;
        $tail = null;
        foreach ($menus as $i => $m) {
            $key = is_array($m) ? ($m['routeKey'] ?? null) : null;
            if (in_array($key, self::AFTER, true)) {
                $after = $i;
            }
            if ($tail === null && in_array($key, self::TAIL, true)) {
                $tail = $i;
            }
        }
        $at = $after === null ? ($tail ?? count($menus)) : $after + 1;
        if ($tail !== null && $at > $tail) {
            $at = $tail;
        }

        return $at;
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

    /**
     * 一级菜单：已有（菜单模板表里来的）就只补缺的子项、统一标题；没有就插到 $at。
     *
     * @param  array<int, mixed>  $menus
     * @param  array<string, string>  $entry
     * @param  list<array<string, string>>  $children
     * @return array<int, mixed>
     */
    private function upsertTop(array $menus, array $entry, array $children, int $at): array
    {
        $menus = array_values($menus);
        $i = $this->indexOf($menus, $entry['routeKey']);
        if ($i === null) {
            array_splice($menus, max(0, min($at, count($menus))), 0, [$entry + ['children' => $children]]);

            return $menus;
        }
        $have = [];
        $existing = isset($menus[$i]['children']) && is_array($menus[$i]['children']) ? $menus[$i]['children'] : [];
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
        $menus[$i]['children'] = array_values($existing);
        $menus[$i]['title'] = $entry['title'];
        unset($menus[$i]['i18nKey']);

        return $menus;
    }

    /**
     * 「平台管理」下平铺；没有「平台管理」这一级就连它一起补上（排在「个人中心」之前），逻辑同 InjectBillingPlatformMenu。
     *
     * @param  array<int, mixed>  $menus
     * @param  list<array<string, string>>  $children
     * @return array<int, mixed>
     */
    private function injectPlatform(array $menus, array $children): array
    {
        $menus = array_values($menus);
        $at = $this->indexOf($menus, self::PLATFORM);
        if ($at === null) {
            $parent = ['routeKey' => self::PLATFORM, 'title' => '平台管理', 'localIcon' => 'menu-platform-manage', 'children' => []];
            $at = $this->indexOf($menus, 'user-center') ?? count($menus);
            array_splice($menus, $at, 0, [$parent]);
        }
        $existing = isset($menus[$at]['children']) && is_array($menus[$at]['children']) ? $menus[$at]['children'] : [];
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
        $menus[$at]['children'] = array_values($existing);

        return $menus;
    }
}

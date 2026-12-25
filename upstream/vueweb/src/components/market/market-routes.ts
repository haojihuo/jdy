import type { RouteMeta } from 'vue-router';
import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 应用市场全部页面的路由 meta（契约 §8 routeKey 表，含 MF2 的伙伴端 / 平台端页面；由 overlay/patches.d/79-market-fe.mjs
 * 合并进 router/routes/index.ts 的 moduleRoutePatches）。照合作伙伴 J 包 components/partner/partner-routes.ts 的写法。
 *
 * 为什么集中在这里：views/app-market、views/partner-center、views/platform-manage 的模块级 routes.ts 不在任何包的白名单里；
 * 集中一处给标题、图标、requiresServerMenu，MF2 不需要再写 meta（MF2 只读本文件）。
 * 菜单是否出现、顺序、标题以网关 InjectMarketMenus 下发为准（MG）；这里管页签 / 面包屑 / 浏览器标题与准入。
 *
 * 规则：
 *   - 菜单页全部 requiresServerMenu（市场没开、开关没开的人直接输地址进不来）；
 *   - 隐藏页 hideInMenu + activeMenu 挂到 InjectMarketMenus::HIDDEN 指定的父菜单，也打 requiresServerMenu：
 *     准入可接受的 key 包含 activeMenu（router/server-menu-access.ts serverMenuGrantKeys），父菜单在 = 可进；
 *   - app-market_work-consent 例外：链接经通知发给客户超管，客户企业不一定开了市场菜单，不加准入（后端按超管校验）；
 *   - 中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 * 某个包的页面还没建时，对应条目只会在控制台 warn 一次「未匹配到基础路由」，不影响运行。
 */

function page(name: string, title: string, localIcon: string, extra: Record<string, unknown> = {}): RouteMetaPatch {
  return { name, meta: { title, i18nKey: null, localIcon, requiresServerMenu: true, ...extra } };
}

function hidden(name: string, title: string, activeMenu: string | null, guarded = true): RouteMetaPatch {
  // activeMenu 的类型是 RouteKey：目标页可能由别的包建、还没生成，这里放宽类型
  const meta: Partial<RouteMeta> = { title, i18nKey: null, hideInMenu: true };
  if (activeMenu) meta.activeMenu = activeMenu as never;
  if (guarded && activeMenu) meta.requiresServerMenu = true;
  return { name, meta };
}

export const marketRoutePatches: RouteMetaPatch[] = [
  // —— 企业端一级菜单「应用市场」（网关放在「AI 生成」与「服务商」之间）——
  { name: 'app-market', meta: { title: '应用市场', i18nKey: null, localIcon: 'menu-product-listing', order: 7.5 } },
  page('app-market_home', '市场首页', 'menu-home'),
  page('app-market_search', '分类与搜索', 'menu-product-listing'),
  page('app-market_my-apps', '我的应用', 'menu-cube'),
  page('app-market_orders', '市场订单', 'menu-package-config'),
  page('app-market_after-sales', '售后', 'menu-message-push'),
  page('app-market_services', '服务工单', 'menu-approval-flow'),
  page('app-market_purchase-requests', '采购申请', 'menu-enterprise-audit'),
  page('app-market_cart', '采购清单', 'menu-product-listing'),
  page('app-market_quotes', '询价与报价', 'menu-customer-manage'),
  page('app-market_favorites', '收藏与关注', 'menu-external-permission'),
  hidden('app-market_detail', '商品详情', 'app-market_home'),
  hidden('app-market_topic', '专题', 'app-market_home'),
  hidden('app-market_checkout', '确认订单', 'app-market_home'),
  hidden('app-market_install', '安装向导', 'app-market_my-apps'),
  hidden('app-market_upgrade', '升级与回滚', 'app-market_my-apps'),
  hidden('app-market_work-consent', '作品复用同意', null, false),

  // —— 伙伴端（MF2）：追加到「合作伙伴中心」下 ——
  page('partner-center_market-works', '作品与上架', 'menu-cube'),
  hidden('partner-center_market-work-editor', '作品编辑', 'partner-center_market-works'),
  page('partner-center_market-products', '商品管理', 'menu-product-listing'),
  page('partner-center_market-pricing', '定价助手', 'menu-package-config'),
  page('partner-center_market-sales', '订单与结算', 'menu-data-factory'),
  page('partner-center_market-quotes', '询价与报价', 'menu-customer-manage'),
  page('partner-center_market-promotion', '推广位', 'menu-external-org'),
  page('partner-center_market-apply', '申请上架资格', 'menu-enterprise-audit'),

  // —— 平台端（MF2）：平铺在「平台管理」下 ——
  // product/61：六个菜单；下面其余旧 key 只剩跳转（components/market-govern/market-redirects.ts）
  page('platform-manage_market-products', '商品管理', 'menu-product-listing'),
  page('platform-manage_market-todo', '待我处理', 'menu-approval-flow'),
  page('platform-manage_market-reviews', '上架审核', 'menu-enterprise-audit'),
  page('platform-manage_market-trade', '交易与售后', 'menu-data-factory'),
  page('platform-manage_market-operation', '市场运营', 'menu-home'),
  page('platform-manage_market-settings', '市场设置', 'menu-system-manage'),
  page('platform-manage_market-categories', '市场类目', 'menu-system-manage'),
  page('platform-manage_market-slots', '首页推荐位与专题', 'menu-home'),
  page('platform-manage_market-bundles', '组合商品', 'menu-cube'),
  page('platform-manage_market-price-rules', '定价规则', 'menu-package-config'),
  page('platform-manage_market-orders', '市场订单与授权', 'menu-data-factory'),
  page('platform-manage_market-after-sales', '市场售后与赔付', 'menu-message-push'),
  page('platform-manage_market-feedback', '评价问答与举报', 'menu-message-push'),
  page('platform-manage_market-search', '搜索运营', 'menu-external-permission'),
  page('platform-manage_market-promo', '市场活动', 'menu-product-listing'),
  page('platform-manage_market-installs', '安装任务与残留', 'menu-cube-dynamic-system'),
  page('platform-manage_market-supervision', '市场伙伴监管', 'menu-admin-permission'),
  page('platform-manage_market-applications', '上架申请与白名单', 'menu-enterprise-audit'),
  page('platform-manage_market-quotes', '询价报价监管', 'menu-customer-manage'),
  page('platform-manage_market-marketplace', '伙伴直接收款', 'menu-org-permission'),
  page('platform-manage_market-reports', '市场报表', 'menu-cube-dynamic-system'),
  page('platform-manage_billing-settlements', '伙伴结算', 'menu-data-factory'),
];

export default marketRoutePatches;

/**
 * 合作伙伴中心的专用左侧栏（方案 product/62-合作伙伴中心菜单整理方案.md，做法 B）。
 * 纯数据 + 纯函数，不引 vue，node:test 可直接跑。
 *
 * 只管「怎么显示」：网关 InjectPartnerMenus / InjectMarketMenus / InjectSiteMarketMenu 下发什么就显示什么，
 * 这里改名、排序、分组，不会让没下发的页面出现。能不能打开页面仍由路由守卫看网关下发的原始菜单（store 的 menuConfig），
 * 这里藏掉的菜单不影响直接输地址或打开收藏。
 *
 *   - routeStore.menus（搜索、面包屑用）：合作伙伴中心下平铺、已改名、已排序，还没入驻完成时只留入驻相关的两项；
 *   - 左侧栏（layouts/context 的 siderMenus）：平时「合作伙伴中心」是一个直接点进去的入口；进入伙伴页面后整栏换成
 *     「返回工作台 + 首页 + 分类」。
 * 整体退回：把 PARTNER_SIDER_ENABLED 改成 false 重新构建，或恢复上一份 dist。
 */

export const PARTNER_SIDER_ENABLED = true;

export const PARTNER_ROOT = 'partner-center';
export const PARTNER_HOME = 'partner-center_overview';
export const PARTNER_JOIN = 'partner-join';
/** 「返回工作台」与「查看进度」不是独立路由，用专门的 key，点击由 resolvePartnerMenuTarget 换成真实地址 */
export const PARTNER_BACK_KEY = 'partner-center--back';
export const PARTNER_PROGRESS_KEY = 'partner-join--progress';
/** 菜单还没拿到 / 没拿到时的占位项：不能当成「没入驻」 */
export const PARTNER_LOADING_KEY = 'partner-center--loading';
export const PARTNER_RETRY_KEY = 'partner-center--retry';

/** GET /users/menu 的状态：loading 正在取，ready 取到了（含空菜单），failed 没取到 */
export type MenuLoadState = 'loading' | 'ready' | 'failed';
/** 入驻完成（ACTIVE 及以后）的伙伴，MenuContext 一定会下发这一项；申请中 / 入驻中不会 */
const ESTABLISHED_MARK = 'partner-center_score';

export interface PartnerPageDef {
  key: string;
  title: string;
  localIcon: string;
  /** 一句话说明（首页快捷入口用） */
  desc: string;
  /** 旧名字：菜单搜索里输入旧名字也能找到 */
  alias: string;
}

export interface PartnerGroupDef {
  key: string;
  title: string;
  localIcon: string;
  items: PartnerPageDef[];
}

function p(key: string, title: string, localIcon: string, desc: string, alias: string): PartnerPageDef {
  return { key: `partner-center_${key}`, title, localIcon, desc, alias };
}

export const PARTNER_HOME_PAGE = p('overview', '伙伴首页', 'menu-home', '待办、收入和最近订单', '伙伴概览');

export const PARTNER_GROUPS: PartnerGroupDef[] = [
  {
    key: 'partner-center--g-promo',
    title: '推广拓客',
    localIcon: 'menu-message-push',
    items: [
      p('promo', '邀请码与推广视频', 'menu-qr-code', '拿邀请码、推广链接和推广视频', '推广'),
      p('distribution', '分销赚佣金', 'menu-external-permission', '帮别人卖商品，成交拿佣金', '分销中心'),
      p('pool', '客户线索', 'menu-data-factory', '领取线索、主动联系企业', '公海池与线索'),
    ],
  },
  {
    key: 'partner-center--g-customer',
    title: '客户与接单',
    localIcon: 'menu-customer-manage',
    items: [
      p('customers', '我的客户', 'menu-customer-manage', '处理合作申请，跟进合作客户', '合作与客户'),
      p('delegations', '委托工作台', 'menu-cube', '接受客户委托，进入客户系统干活', '委托工作台'),
      p('site-projects', '官网代建', 'menu-website', '替客户做官网', '代建项目'),
      p('market-quotes', '客户询价', 'menu-approval-flow', '客户来询价，在这里报价', '询价与报价'),
    ],
  },
  {
    key: 'partner-center--g-goods',
    title: '商品上架',
    localIcon: 'menu-product-listing',
    items: [
      p('market-products', '商品管理', 'menu-product-listing', '看在售商品，改价格和规格', '商品管理'),
      p('market-works', '作品与上架', 'menu-cube-system', '把做好的系统打包、提交审核', '作品与上架'),
      p('site-kit', '官网素材制作', 'menu-website', '做官网主题和区块来卖', '官网素材'),
      p('market-pricing', '定价试算', 'menu-package-config', '算一算卖多少钱、能拿多少', '定价助手'),
      p('market-promotion', '付费推广位', 'menu-message-push', '花钱让商品排得更靠前', '推广位'),
      p('market-apply', '申请上架资格', 'menu-enterprise-audit', '还不能上架时，在这里申请', '申请上架资格'),
    ],
  },
  {
    key: 'partner-center--g-income',
    title: '收入与结算',
    localIcon: 'menu-data-factory',
    items: [
      p('earnings', '推广佣金与提现', 'menu-package-config', '看佣金、对账单、提现', '推广收益'),
      p('market-sales', '商品订单与货款', 'menu-data-factory', '看订单、处理售后、结算货款', '订单与结算'),
    ],
  },
  {
    key: 'partner-center--g-profile',
    title: '资料与团队',
    localIcon: 'menu-basic-settings',
    items: [
      p('profile', '资料与主页', 'menu-enterprise-audit', '客户看到的介绍、案例和联系方式', '资料与主页'),
      p('memberships', '合作身份与等级', 'menu-admin-permission', '当前身份、等级和分成比例', '我的合作身份 身份与套餐'),
      p('score', '评分与投诉', 'menu-approval-flow', '服务评分、投诉和申诉', '我的评分'),
      p('team', '团队成员', 'menu-internal-org', '让同事一起处理伙伴事务', '团队分工'),
    ],
  },
];

const PAGES: PartnerPageDef[] = [PARTNER_HOME_PAGE, ...PARTNER_GROUPS.flatMap((g) => g.items)];
const PAGE_MAP = new Map(PAGES.map((x) => [x.key, x]));
const PAGE_ORDER = new Map(PAGES.map((x, i) => [x.key, i]));

export function partnerPageDef(key: string): PartnerPageDef | undefined {
  return PAGE_MAP.get(key);
}

/** 菜单搜索的附加关键词（旧名字）；不是伙伴页面返回空串 */
export function partnerSearchAlias(key: string): string {
  return PARTNER_SIDER_ENABLED ? (PAGE_MAP.get(key)?.alias ?? '') : '';
}

/** 前端菜单节点的最小形状（App.Global.Menu 的子集；icon 由调用方生成） */
export interface PartnerMenuNode {
  key: string;
  label: string;
  children?: PartnerMenuNode[];
  [k: string]: unknown;
}

/** 造一个网关没有下发的节点（返回、申请入驻、查看进度、分类标题）；routeKey / 图标由调用方补 */
export type PartnerNodeFactory<T> = (input: { key: string; label: string; localIcon: string; routeKey: string }) => T;

export type PartnerStage = 'none' | 'onboarding' | 'established';

/** 从网关下发的菜单判断阶段：没有合作伙伴中心 = 未入驻；有但没有评分页 = 申请中 / 入驻中 */
export function partnerStage(menus: readonly PartnerMenuNode[] | undefined): PartnerStage {
  const kids = menus?.find((m) => m.key === PARTNER_ROOT)?.children;
  if (!kids) return 'none';
  return kids.some((c) => c.key === ESTABLISHED_MARK) ? 'established' : 'onboarding';
}

function joinNodes<T extends PartnerMenuNode>(make: PartnerNodeFactory<T>): T[] {
  return [
    make({ key: PARTNER_JOIN, label: '申请入驻', localIcon: 'menu-enterprise-audit', routeKey: PARTNER_JOIN }),
    make({ key: PARTNER_PROGRESS_KEY, label: '查看进度', localIcon: 'menu-approval-flow', routeKey: PARTNER_JOIN }),
  ];
}

/**
 * 菜单入库前的整理：改名 + 按分类顺序排（表里没有的新页面原名排在最后，不丢）。
 * 还没入驻完成时换成「申请入驻 / 查看进度」。其他一级菜单原样返回。
 */
export function arrangePartnerMenus<T extends PartnerMenuNode>(menus: T[], make: PartnerNodeFactory<T>): T[] {
  if (!PARTNER_SIDER_ENABLED) return menus;
  const stage = partnerStage(menus);
  if (stage === 'none') return menus;
  return menus.map((m) => {
    if (m.key !== PARTNER_ROOT) return m;
    if (stage === 'onboarding') return { ...m, children: joinNodes(make) };
    const kids = (m.children ?? []) as T[];
    const rank = (k: string) => PAGE_ORDER.get(k) ?? PAGES.length;
    const children = kids
      .map((c) => {
        const def = PAGE_MAP.get(c.key);
        return def ? { ...c, label: def.title } : c;
      })
      .sort((a, b) => rank(a.key) - rank(b.key));
    return { ...m, children };
  });
}

/** 当前页面是否用伙伴中心的左侧栏 */
export function isPartnerArea(routeName: unknown): boolean {
  return (
    PARTNER_SIDER_ENABLED &&
    typeof routeName === 'string' &&
    (routeName === PARTNER_JOIN || routeName === PARTNER_ROOT || routeName.startsWith(`${PARTNER_ROOT}_`))
  );
}

export interface PartnerSiderOptions {
  load?: MenuLoadState;
  /** 已经是伙伴、又有另一种身份在申请：完整菜单之外再给「查看进度」 */
  pending?: boolean;
}

/** 伙伴中心里的左侧栏：返回工作台 + 首页 + 分类（空分类不出现）；入参是 arrangePartnerMenus 之后的菜单 */
export function partnerSiderMenus<T extends PartnerMenuNode>(
  menus: readonly T[],
  make: PartnerNodeFactory<T>,
  options: PartnerSiderOptions = {},
): T[] {
  const back = make({ key: PARTNER_BACK_KEY, label: '返回工作台', localIcon: 'common-arrow-left', routeKey: 'home' });
  if (options.load === 'loading') {
    return [back, make({ key: PARTNER_LOADING_KEY, label: '菜单加载中…', localIcon: 'menu-default', routeKey: 'home' })];
  }
  if (options.load === 'failed') {
    return [back, make({ key: PARTNER_RETRY_KEY, label: '加载失败，点此重试', localIcon: 'menu-exception', routeKey: 'home' })];
  }
  const root = menus.find((m) => m.key === PARTNER_ROOT);
  const kids = (root?.children ?? []) as T[];
  if (!kids.some((c) => c.key === ESTABLISHED_MARK)) return [back, ...joinNodes(make)];

  const out: T[] = [back];
  const used = new Set<string>();
  const byKey = new Map(kids.map((c) => [c.key, c]));
  const home = byKey.get(PARTNER_HOME);
  if (home) {
    out.push(home);
    used.add(PARTNER_HOME);
  }
  if (options.pending) out.push(joinNodes(make)[1]);
  PARTNER_GROUPS.forEach((g) => {
    const items = g.items.flatMap((d) => byKey.get(d.key) ?? []);
    if (!items.length) return;
    items.forEach((c) => used.add(c.key));
    out.push({
      ...make({ key: g.key, label: g.title, localIcon: g.localIcon, routeKey: g.key }),
      children: items,
    });
  });
  // 以后新增、还没归类的页面直接排在最后，不让它消失
  out.push(...kids.filter((c) => !used.has(c.key)));
  return out;
}

/** 工作台左侧栏：「合作伙伴中心」收成一个入口，其余不动 */
export function mainSiderMenus<T extends PartnerMenuNode>(menus: readonly T[]): T[] {
  if (!PARTNER_SIDER_ENABLED) return [...menus];
  return menus.map((m) => {
    if (m.key !== PARTNER_ROOT) return m;
    const { children: _, ...rest } = m;
    return rest as T;
  });
}

/** 伙伴左侧栏默认展开哪些分类：项目少就全展开；多的时候只展开当前页面所在的分类 */
export const PARTNER_EXPAND_ALL_MAX = 10;

export function partnerOpenKeys(sider: readonly PartnerMenuNode[], selectedKey: string): string[] {
  const groups = sider.filter((m) => m.children?.length);
  const leaves = groups.reduce((n, g) => n + (g.children?.length ?? 0), 0);
  if (leaves <= PARTNER_EXPAND_ALL_MAX) return groups.map((g) => g.key);
  return groups.filter((g) => g.children?.some((c) => c.key === selectedKey)).map((g) => g.key);
}

function filled(v: unknown): boolean {
  return typeof v === 'string' && v !== '';
}

/** 伙伴区域里左侧栏该高亮哪一项；不归这里管的返回 null */
export function partnerSelectedKey(
  route: { name?: unknown; query: Record<string, unknown> },
  stage: PartnerStage,
  pending = false,
): string | null {
  if (!isPartnerArea(route.name)) return null;
  if (route.name === PARTNER_JOIN) {
    const progress = route.query.tab === 'mine' || filled(route.query.no) || filled(route.query.instance);
    // 已入驻的伙伴来办续费、加身份、退出等手续，都是从「合作身份与等级」过来的
    if (stage === 'established') return progress && pending ? PARTNER_PROGRESS_KEY : 'partner-center_memberships';
    return progress ? PARTNER_PROGRESS_KEY : PARTNER_JOIN;
  }
  // 入驻中的概览页显示的就是进度；资料、团队是从进度里点进去的，左侧栏没有它们自己的项
  if (stage !== 'established') return PARTNER_PROGRESS_KEY;
  return null;
}

/** 点击专用菜单项时去哪；普通菜单返回 null，走原来的跳转 */
export function resolvePartnerMenuTarget(
  key: string,
  stage: PartnerStage,
): { name: string; query?: Record<string, string> } | null {
  if (!PARTNER_SIDER_ENABLED) return null;
  if (key === PARTNER_BACK_KEY) return { name: 'home' };
  if (key === PARTNER_PROGRESS_KEY) return { name: PARTNER_JOIN, query: { tab: 'mine' } };
  if (key === PARTNER_ROOT) {
    return stage === 'established' ? { name: PARTNER_HOME } : { name: PARTNER_JOIN, query: { tab: 'mine' } };
  }
  return null;
}

/** 路由 meta 标题跟着改名（页签、浏览器标题）；只改标题，其余 meta 不动 */
export function withPartnerCenterTitles<T extends { name: string; meta?: object }>(patches: T[]): T[] {
  if (!PARTNER_SIDER_ENABLED) return patches;
  return patches.map((x) => {
    const def = PAGE_MAP.get(x.name);
    return def ? { ...x, meta: { ...x.meta, title: def.title } } : x;
  });
}

/**
 * 「返回工作台」回到进伙伴中心之前的页面：只记工作台这边的普通页面；没有记录（直接打开网址、刷新）或那一页现在没权限，就回首页。
 * 伙伴区域、登录、异常页一律不记，所以不会来回跳。
 */
export function isReturnableRoute(route: { name?: unknown; meta?: { constant?: unknown } }): boolean {
  const name = typeof route.name === 'string' ? route.name : '';
  if (!name || route.meta?.constant || isPartnerArea(name)) return false;
  return !['root', 'not-found', 'login', '403', '404', '500', 'delegate-enter'].includes(name) && !name.startsWith('exception');
}

/** 路由守卫判了「没权限」，但其实是菜单没取到：改去说明「菜单没有加载出来」的页面（仍不放行）；返回 null 表示按原样处理 */
export function menuFailedRedirect(
  decision: { kind: string; name?: string },
  load: MenuLoadState,
  to: { name?: unknown; fullPath: string },
): { name: '403'; query: { reason: 'menu-failed'; from: string } } | null {
  if (decision.kind !== 'redirect' || decision.name !== '403' || load === 'ready' || !isPartnerArea(to.name)) return null;
  return { name: '403', query: { reason: 'menu-failed', from: to.fullPath } };
}

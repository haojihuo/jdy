/**
 * 应用市场管理：17 个旧菜单折成 6 个（契约 product/61 §12.1）。纯数据 + 纯函数，不引 vue，node:test 直接跑。
 *
 * 网关照旧下发旧 routeKey，这里只换菜单的样子：一个标签显示不显示，只看它对应的旧 key 有没有下发。
 * 旧 key 仍留在准入集合里（store/modules/route），所以没有放宽，也没有收紧谁能看什么。
 */

export interface MarketTab {
  /** 网址里的 ?tab= */
  name: string;
  label: string;
  /** 收到其中任意一个旧 key 才显示 */
  from: string[];
  /** 菜单搜索时一起能搜到的原名 */
  alias?: string;
}

export interface MarketMenu {
  key: string;
  path: string;
  title: string;
  localIcon: string;
  tabs: MarketTab[];
}

const K = (name: string) => `platform-manage_market-${name}`;
const P = (name: string) => `/platform-manage/market-${name}`;

/** 有审批单的旧页面：有其中任意一个，就能看到「待我处理」；里面每一栏再按接口返回决定 */
export const TODO_FROM = [K('products'), K('bundles'), K('price-rules'), K('orders'), K('after-sales')];

export const MARKET_MENUS: MarketMenu[] = [
  {
    key: K('products'),
    path: P('products'),
    title: '商品管理',
    localIcon: 'menu-product-listing',
    tabs: [
      { name: 'products', label: '商品', from: [K('products')], alias: '市场商品' },
      { name: 'bundles', label: '组合商品', from: [K('bundles')], alias: '组合与补贴' },
    ],
  },
  {
    key: K('todo'),
    path: P('todo'),
    title: '待我处理',
    localIcon: 'menu-approval-flow',
    tabs: [
      { name: 'pending', label: '待审批', from: TODO_FROM, alias: '双人待办' },
      { name: 'mine', label: '我发起的', from: [K('products')] },
      { name: 'done', label: '已处理', from: [K('products')] },
      { name: 'appeals', label: '伙伴申诉', from: [K('products')] },
    ],
  },
  {
    key: K('reviews'),
    path: P('reviews'),
    title: '上架审核',
    localIcon: 'menu-enterprise-audit',
    tabs: [
      { name: 'reviews', label: '商品审核', from: [K('reviews')], alias: '上架审核' },
      { name: 'access', label: '上架资格', from: [K('applications')], alias: '上架申请与白名单' },
      { name: 'partners', label: '伙伴监管', from: [K('supervision')], alias: '市场伙伴监管' },
    ],
  },
  {
    key: K('trade'),
    path: P('trade'),
    title: '交易与售后',
    localIcon: 'menu-data-factory',
    tabs: [
      { name: 'orders', label: '订单与授权', from: [K('orders')], alias: '市场订单与授权' },
      { name: 'after-sales', label: '售后与赔付', from: [K('after-sales')], alias: '市场售后与赔付' },
      { name: 'quotes', label: '询价报价', from: [K('quotes')], alias: '询价报价监管' },
    ],
  },
  {
    key: K('operation'),
    path: P('operation'),
    title: '市场运营',
    localIcon: 'menu-home',
    tabs: [
      { name: 'slots', label: '首页推荐位', from: [K('slots')], alias: '坑位与专题' },
      { name: 'promo', label: '市场活动', from: [K('promo')] },
      { name: 'search', label: '搜索运营', from: [K('search')] },
      { name: 'feedback', label: '评价与问答', from: [K('feedback')], alias: '评价问答与举报' },
      { name: 'reports', label: '市场报表', from: [K('reports')] },
    ],
  },
  {
    key: K('settings'),
    path: P('settings'),
    title: '市场设置',
    localIcon: 'menu-system-manage',
    tabs: [
      { name: 'categories', label: '类目', from: [K('categories')], alias: '市场类目' },
      { name: 'price-rules', label: '定价规则', from: [K('price-rules')] },
      { name: 'marketplace', label: '伙伴直接收款', from: [K('marketplace')], alias: '撮合制' },
      { name: 'installs', label: '安装任务', from: [K('installs')], alias: '安装任务与残留' },
    ],
  },
];

/** 全部旧 key（网关会下发的那 17 个） */
export const LEGACY_KEYS: string[] = [...new Set(MARKET_MENUS.flatMap((m) => m.tabs.flatMap((t) => t.from)))];

export function marketMenu(key: string): MarketMenu | undefined {
  return MARKET_MENUS.find((m) => m.key === key);
}

export interface TabOptions {
  /** false = 退款入口整体隐藏，售后标签一起不显示 */
  showAfterSales?: boolean;
}

export function visibleTabs(menuKey: string, granted: ReadonlySet<string>, opt: TabOptions = {}): MarketTab[] {
  return (marketMenu(menuKey)?.tabs ?? []).filter(
    (t) => t.from.some((k) => granted.has(k)) && !(t.name === 'after-sales' && opt.showAfterSales === false),
  );
}

// ---------------- 菜单折叠 ----------------

interface MenuItemLike {
  routeKey?: string;
  children?: MenuItemLike[];
}

function collect(items: readonly MenuItemLike[] | undefined, into: Set<string>) {
  for (const i of items ?? []) {
    if (i.routeKey) into.add(i.routeKey);
    collect(i.children, into);
  }
  return into;
}

export function collectKeys(items: readonly MenuItemLike[] | undefined): Set<string> {
  return collect(items, new Set());
}

/** 把每一层里的旧市场菜单换成新的六项，放在这一层第一个旧菜单的位置；其他菜单不动 */
export function foldMarketMenus<T extends MenuItemLike>(items: readonly T[], opt: TabOptions = {}): T[] {
  const granted = collectKeys(items);
  const legacy = new Set(LEGACY_KEYS);
  let placed = false;
  const walk = (list: readonly MenuItemLike[]): MenuItemLike[] => {
    const out: MenuItemLike[] = [];
    for (const i of list) {
      if (i.routeKey && legacy.has(i.routeKey)) {
        if (!placed) {
          placed = true;
          for (const m of MARKET_MENUS) {
            if (visibleTabs(m.key, granted, opt).length) {
              out.push({ routeKey: m.key, title: m.title, localIcon: m.localIcon } as MenuItemLike);
            }
          }
        }
        continue;
      }
      out.push(i.children ? { ...i, children: walk(i.children) } : i);
    }
    return out;
  };
  return walk(items) as T[];
}

// ---------------- 旧网址 ----------------

type Query = Record<string, any>;
export interface MarketTarget {
  path: string;
  query: Query;
}

/** 旧路由 name → 新菜单 + 标签。market-products、market-reviews 名字没变，不在这里 */
export const LEGACY_ROUTES: Record<string, { path: string; tab: string }> = Object.fromEntries(
  MARKET_MENUS.flatMap((m) =>
    m.key === K('todo')
      ? []
      : m.tabs.filter((t) => t.from[0] !== m.key).map((t) => [t.from[0], { path: m.path, tab: t.name }]),
  ),
);

/** 旧页面自己用的 ?tab= 换名叫 sub，免得和新菜单的 tab 撞上；去「双人审核」的直接到待我处理 */
export function legacyTarget(name: string, query: Query = {}): MarketTarget | null {
  const to = LEGACY_ROUTES[name];
  if (!to) return null;
  const { tab, ...rest } = query;
  if (tab === 'dual') return { path: P('todo'), query: { ...rest, tab: 'pending' } };
  return { path: to.path, query: { ...rest, tab: to.tab, ...(tab ? { sub: tab } : {}) } };
}

/** 后端通知里两个从来打不开的网址，也接住 */
export const BROKEN_LINKS: { name: string; path: string; to: (q: Query) => MarketTarget }[] = [
  {
    name: 'platform-manage_market-link-reviews',
    path: '/platform-manage/market/reviews',
    to: (q) => ({ path: P('reviews'), query: { ...q, tab: 'reviews' } }),
  },
  {
    name: 'platform-manage_market-link-promotions',
    path: '/platform-manage/market-promotions',
    to: (q) => ({ path: P('operation'), query: { ...q, tab: 'slots', sub: 'promos' } }),
  },
];

/** 把一条旧网址（带参数）换成新网址；不是旧市场网址就原样返回 */
export function migrateFullPath(routeKey: string, fullPath: string): string {
  const [head, hash = ''] = fullPath.split('#');
  const i = head.indexOf('?');
  const query = i < 0 ? {} : Object.fromEntries(new URLSearchParams(head.slice(i + 1)));
  const to = legacyTarget(routeKey, query);
  if (!to) return fullPath;
  const qs = new URLSearchParams(to.query).toString();
  return `${to.path}${qs ? `?${qs}` : ''}${hash ? `#${hash}` : ''}`;
}

interface TabLike {
  id: string;
  routeKey: string;
  routePath: string;
  fullPath: string;
  label: string;
}

/** 浏览器里存着的旧页签：换到新菜单，名字也换；同一个菜单只留一个由调用方去重 */
export function migrateTabs<T extends TabLike>(tabs: readonly T[]): T[] {
  return tabs.map((t) => {
    const fullPath = migrateFullPath(t.routeKey, t.fullPath);
    if (fullPath === t.fullPath) return t;
    const path = fullPath.split(/[?#]/)[0];
    const menu = MARKET_MENUS.find((m) => m.path === path)!;
    return { ...t, id: path, routeKey: menu.key, routePath: path, fullPath, label: menu.title };
  });
}

// ---------------- 菜单搜索 ----------------

export interface MarketSearchItem {
  key: string;
  label: string;
  routeKey: string;
  routePath: string;
}

/** 每个标签一条，搜新名、原名都能到；菜单自己那条由调用方保留 */
export function marketSearchItems(granted: ReadonlySet<string>, opt: TabOptions = {}): MarketSearchItem[] {
  return MARKET_MENUS.flatMap((m) =>
    visibleTabs(m.key, granted, opt).map((t) => ({
      key: `${m.key}?${t.name}`,
      label: `${m.title} / ${t.label}${t.alias && t.alias !== t.label && t.alias !== m.title ? `（原「${t.alias}」）` : ''}`,
      routeKey: m.key,
      routePath: `${m.path}?tab=${t.name}`,
    })),
  );
}

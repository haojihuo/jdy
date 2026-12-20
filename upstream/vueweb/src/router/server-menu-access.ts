/**
 * 当前账号、当前企业的菜单授权判断。
 *
 * 只认 GET /users/menu 成功返回的 routeKey。父级 key 不会自动放开子页面。
 * 菜单请求失败、尚未加载，或调用方仍持有兜底菜单时，一律不授权。
 */

export interface MenuGrantNode {
  routeKey?: string;
  children?: MenuGrantNode[];
}

export interface MenuLoadDecision {
  authoritative: boolean;
  menus: MenuGrantNode[] | null;
}

/** 合法载荷包含空数组。空数组表示没有授权，不是请求失败。 */
export function isUserMenuPayload(data: unknown): data is { menus: MenuGrantNode[] } {
  if (!data || typeof data !== 'object') return false;
  return Array.isArray((data as { menus?: unknown }).menus);
}

/**
 * 把菜单接口结果收成可授权状态。
 * 无 token、请求失败、载荷非法时 menus 为 null，调用方不得回填全量菜单。
 */
export function resolveMenuLoad(input: {
  hasToken: boolean;
  payload: unknown;
  failed: boolean;
}): MenuLoadDecision {
  if (!input.hasToken || input.failed || !isUserMenuPayload(input.payload)) {
    return { authoritative: false, menus: null };
  }

  return { authoritative: true, menus: input.payload.menus };
}

export function collectMenuRouteKeys(
  items: readonly MenuGrantNode[],
  keys: Set<string> = new Set(),
): Set<string> {
  items.forEach((item) => {
    if (item.routeKey) keys.add(item.routeKey);
    if (item.children?.length) collectMenuRouteKeys(item.children, keys);
  });
  return keys;
}

/** 未完成授权时，即使 menus 里有兜底 key 也不放行。 */
export function hasMenuGrant(
  authoritative: boolean,
  menus: readonly MenuGrantNode[],
  routeKey: string,
): boolean {
  if (!authoritative || routeKey === '') return false;
  return collectMenuRouteKeys(menus).has(routeKey);
}

const CUBE_MENU_KEY = 'cube';
const CUBE_PAGE_KEY = 'cube_system-manage';

/**
 * 受限路由可接受的菜单 key。
 * 动态系统页的 routeKey 不在 /users/menu 中，只认 cube 这一级菜单，不认更宽的父级。
 */
export function serverMenuGrantKeys(routeName: string, activeMenu: string): string[] {
  const keys: string[] = [];
  if (routeName) keys.push(routeName);
  if (activeMenu && activeMenu !== routeName) keys.push(activeMenu);
  if (
    (routeName === CUBE_PAGE_KEY || activeMenu === CUBE_PAGE_KEY) &&
    !keys.includes(CUBE_MENU_KEY)
  ) {
    keys.push(CUBE_MENU_KEY);
  }
  return keys;
}

export function isServerMenuGranted(
  routeName: string,
  activeMenu: string,
  menuGranted: (routeKey: string) => boolean,
): boolean {
  return serverMenuGrantKeys(routeName, activeMenu).some((key) => menuGranted(key));
}

export type RouteAccessName = 'login' | 'root' | '403' | 'user-center_change-password';

export type RouteAccessDecision =
  | { kind: 'next' }
  | { kind: 'need-wechat' }
  | { kind: 'redirect'; name: RouteAccessName; query?: Record<string, string> };

export function decideRouteAccess(input: {
  routeName: string;
  isConstant: boolean;
  requiresServerMenu: boolean;
  requiresWechatService: boolean;
  activeMenu: string;
  isLogin: boolean;
  mustChangePassword: boolean;
  wechatResolved: boolean;
  wechatAccess: 'edit' | 'none' | null;
  menuGranted: (routeKey: string) => boolean;
}): RouteAccessDecision {
  if (input.routeName === 'login' && input.isLogin) {
    return { kind: 'redirect', name: 'root' };
  }

  if (input.isConstant) return { kind: 'next' };
  if (!input.isLogin) return { kind: 'redirect', name: 'login' };

  if (
    input.mustChangePassword &&
    input.routeName !== 'user-center_change-password' &&
    input.routeName !== 'login'
  ) {
    return {
      kind: 'redirect',
      name: 'user-center_change-password',
      query: { forced: '1' },
    };
  }

  if (input.requiresWechatService) {
    if (!input.wechatResolved) return { kind: 'need-wechat' };
    if (input.wechatAccess !== 'edit') return { kind: 'redirect', name: '403' };
  }

  if (
    input.requiresServerMenu &&
    !isServerMenuGranted(input.routeName, input.activeMenu, input.menuGranted)
  ) {
    return { kind: 'redirect', name: '403' };
  }

  return { kind: 'next' };
}

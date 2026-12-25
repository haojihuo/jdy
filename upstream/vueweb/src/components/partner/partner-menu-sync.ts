import { fetchGetUserMenu } from '@/service/api';
import { useRouteStore } from '@/store/modules/route';
import { type MenuGrantNode, collectMenuRouteKeys, isUserMenuPayload } from '@/router/server-menu-access';
import { partnerRoutePatches } from './partner-routes';

/**
 * 让当前页面手里的菜单跟上伙伴身份的变化（菜单平时只在登录时拉一次）。
 * routeStore.refreshAuthoritativeMenu() 会先清空菜单再拉，拉失败侧栏就空了；所以先试拉一次，
 * 拉到了、而且伙伴中心的菜单确有增减，才真正刷新。
 */

const OVERVIEW = 'partner-center_overview';
const PREFIX = 'partner-center_';
const KNOWN_KEYS = partnerRoutePatches.map((p) => p.name).filter((n) => n.startsWith(PREFIX));

/** 当前菜单里有没有合作伙伴中心（与路由守卫用的是同一份授权） */
export function partnerMenuReady(): boolean {
  return useRouteStore().hasAuthoritativeMenuRoute(OVERVIEW);
}

let inflight: Promise<void> | null = null;

export function syncPartnerMenu(): Promise<void> {
  inflight ??= run().finally(() => {
    inflight = null;
  });
  return inflight;
}

async function run(): Promise<void> {
  const store = useRouteStore();
  try {
    const { data, error } = await fetchGetUserMenu();
    if (error || !isUserMenuPayload(data)) return;
    const fresh = collectMenuRouteKeys(data.menus as MenuGrantNode[]);
    const keys = new Set([...KNOWN_KEYS, ...[...fresh].filter((k) => k.startsWith(PREFIX))]);
    if ([...keys].some((k) => fresh.has(k) !== store.hasAuthoritativeMenuRoute(k))) await store.refreshAuthoritativeMenu();
  } catch {
    // 拉不到就保持现在的菜单，不打扰用户
  }
}

import type { RouteLocation } from 'vue-router';
import type { ElegantRoute } from '@elegant-router/types';
import { BROKEN_LINKS, LEGACY_ROUTES, legacyTarget } from './market-admin-nav';

/**
 * 旧市场网址全部改成跳转，带着原来的参数去新位置（通知、收藏、别人发的链接都还能用）。
 * 跳转本身不判权限；到了新页面按那里的菜单权限判断。
 */
export function applyMarketRedirects(routes: ElegantRoute[]): ElegantRoute[] {
  return routes.map((r) => {
    if (r.name !== 'platform-manage' || !r.children) return r;
    const children = r.children.map((c) => {
      if (!(c.name in LEGACY_ROUTES)) return c;
      const { component: _drop, ...rest } = c as Record<string, any>;
      return {
        ...rest,
        meta: { ...c.meta, hideInMenu: true, requiresServerMenu: false },
        redirect: (to: RouteLocation) => ({ ...legacyTarget(c.name, to.query)!, hash: to.hash }),
      };
    });
    const extra = BROKEN_LINKS.map((l) => ({
      name: l.name,
      path: l.path,
      meta: { title: '应用市场', i18nKey: null, hideInMenu: true },
      redirect: (to: RouteLocation) => ({ ...l.to(to.query), hash: to.hash }),
    }));
    return { ...r, children: [...children, ...extra] } as unknown as ElegantRoute;
  });
}

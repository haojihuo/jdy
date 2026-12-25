import type { RouteLocationNormalizedLoaded, RouteRecordRaw, _RouteRecordBase } from 'vue-router';
import type {
  ElegantConstRoute,
  LastLevelRouteKey,
  RouteKey,
  RouteMap,
} from '@elegant-router/types';
import type { SystemConfigItem } from '@/service/mock/system-config';
import { useSvgIcon } from '@/hooks/common/icon';
import { getRoutePath } from '@/router/elegant/transform';
import { createStaticRoutes } from '@/router/routes';
import { PARTNER_PROGRESS_KEY } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider: import
import { $t } from '@/locales';

/** 后端菜单 legacy `icon: 'mdi:xxx'` 到本地 SVG 的兼容映射 */
const MENU_ICON_LOCAL_ICON_MAP: Record<string, string> = {
  'mdi:monitor-dashboard': 'menu-home',
  'mdi:view-dashboard-outline': 'menu-platform-manage',
  'mdi:package-variant': 'menu-package-config',
  'mdi:account-tie-outline': 'menu-customer-manage',
  'mdi:shield-check-outline': 'menu-enterprise-audit',
  'mdi:storefront-outline': 'menu-product-listing',
  'mdi:account-group-outline': 'menu-org-permission',
  'mdi:sitemap-outline': 'menu-internal-org',
  'mdi:shield-cog-outline': 'menu-system-manage',
  'mdi:account-cog-outline': 'menu-system-manage',
  'mdi:account-key-outline': 'menu-admin-permission',
  'mdi:account-multiple-plus-outline': 'menu-external-org',
  'mdi:shield-account-outline': 'menu-external-permission',
  'mdi:cog-outline': 'menu-basic-settings',
  'mdi:cube-outline': 'menu-cube',
  'mdi:chart-timeline-variant': 'menu-approval-flow',
  'mdi:factory': 'menu-data-factory',
  'mdi:bell-outline': 'menu-message-push',
  'mdi:qrcode': 'menu-qr-code',
  'mdi:server-network': 'menu-cube-dynamic-system',
  'mdi:menu': 'menu-default',
  'ant-design:exception-outlined': 'menu-exception',
  'ic:baseline-block': 'menu-exception-403',
  'ic:baseline-web-asset-off': 'menu-exception-404',
  'ic:baseline-wifi-off': 'menu-exception-500',
};

function resolveLocalMenuIcon(icon?: string, localIcon?: string) {
  return localIcon || (icon ? MENU_ICON_LOCAL_ICON_MAP[icon] : undefined) || 'menu-default';
}

/**
 * Build sidebar menus from backend menu config (order = array order).
 */
export function getGlobalMenusFromBackendConfig(config: App.Menu.Config): App.Global.Menu[] {
  const { SvgIconVNode } = useSvgIcon();

  function mapItem(item: App.Menu.Item): App.Global.Menu {
    const routeKey = item.routeKey as RouteKey;
    const routePath = getRoutePath(routeKey) as RouteMap[RouteKey];
    const i18nKey = item.i18nKey;
    const label = i18nKey ? $t(i18nKey) : (item.title ?? item.routeKey);

    const menu: App.Global.Menu = {
      key: routeKey,
      label,
      i18nKey: i18nKey ?? null,
      routeKey,
      routePath,
      icon: SvgIconVNode({
        localIcon: resolveLocalMenuIcon(item.icon, item.localIcon),
        fontSize: item.iconFontSize ?? 20,
      }),
    };

    if (item.children?.length) {
      menu.children = item.children.map(mapItem);
    }

    return menu;
  }

  return (config.menus ?? []).map(mapItem);
}

/** jdy2-partner-sider: 伙伴中心左侧栏里网关没有下发的节点（返回工作台、申请入驻、查看进度、分类标题） */
export function makePartnerMenuNode(input: {
  key: string;
  label: string;
  localIcon: string;
  routeKey: string;
}): App.Global.Menu {
  const { SvgIconVNode } = useSvgIcon();
  const routeKey = input.routeKey as RouteKey;
  const path = getRoutePath(routeKey) ?? '';
  return {
    key: input.key,
    label: input.label,
    i18nKey: null,
    routeKey,
    // 「查看进度」和「申请入驻」是同一页的两个页签，菜单搜索按 routePath 跳转，所以地址要分开
    routePath: (input.key === PARTNER_PROGRESS_KEY ? `${path}?tab=mine` : path) as RouteMap[RouteKey],
    icon: SvgIconVNode({ localIcon: input.localIcon, fontSize: 20 }),
  };
}

/** 本地路由信息（按路由 name 索引），用于校验后端菜单项是否有对应本地路由 */
interface LocalRouteMenuInfo {
  /** 路由 meta.hideInMenu */
  hideInMenu: boolean;
  /** 是否为可直接访问的页面（component 含 `view.`） */
  isPage: boolean;
}

let localRouteMenuInfoMap: Map<string, LocalRouteMenuInfo> | null = null;

/** 懒构建并缓存「本地静态路由 name → 菜单相关信息」映射 */
function getLocalRouteMenuInfoMap(): Map<string, LocalRouteMenuInfo> {
  if (localRouteMenuInfoMap) return localRouteMenuInfoMap;

  const map = new Map<string, LocalRouteMenuInfo>();

  function visit(route: ElegantConstRoute) {
    map.set(route.name, {
      hideInMenu: Boolean(route.meta?.hideInMenu),
      isPage: Boolean(route.component?.includes('view.')),
    });
    route.children?.forEach(visit);
  }

  const { constantRoutes, authRoutes } = createStaticRoutes();
  [...constantRoutes, ...authRoutes].forEach(visit);

  localRouteMenuInfoMap = map;
  return map;
}

/**
 * 纯后端菜单控制：后端 `/api/v1/users/menu` 返回什么菜单，前端就展示什么菜单。
 *
 * 前端只负责递归清洗：
 *
 * - routeKey 能匹配本地路由才展示（匹配不到则跳过，避免点击 404）
 * - 过滤本地路由 `hideInMenu: true` 的项
 * - children 全部无效时，父级也不展示（除非父级本身是可访问页面）
 * - 其余字段（图标、标题、children 结构、数组顺序）原样透传
 */
export function transformBackendMenuToAppMenu(backendMenus: App.Menu.Item[]): App.Menu.Config {
  const infoMap = getLocalRouteMenuInfoMap();

  function sanitizeItem(item: App.Menu.Item): App.Menu.Item | null {
    const info = infoMap.get(item.routeKey);

    // routeKey 找不到本地路由：跳过
    if (!info) return null;

    // 本地路由声明了 hideInMenu：不展示
    if (info.hideInMenu) return null;

    const { children, ...rest } = item;
    const sanitized: App.Menu.Item = { ...rest };

    if (children?.length) {
      const validChildren = children
        .map(sanitizeItem)
        .filter((child): child is App.Menu.Item => child !== null);

      if (validChildren.length) {
        sanitized.children = validChildren;
      } else if (!info.isPage) {
        // children 全部无效且父级本身不是可访问页面：整个父级不展示
        return null;
      }
    }

    return sanitized;
  }

  const menus = (backendMenus ?? [])
    .map(sanitizeItem)
    .filter((item): item is App.Menu.Item => item !== null);

  return { menus };
}

const CUBE_DYNAMIC_SUB_ROUTE: RouteKey = 'cube_system-manage';

/**
 * 将「cube」主菜单的子项换成当前系统配置列表（点击跳转 `/cube/system-manage` 并带 `systemId`、页签标题）。
 * 若当前用户无可访问系统，则隐藏 CUBE 一级菜单。
 */
export function injectCubeSystemSubmenus(
  menus: App.Global.Menu[],
  systems: SystemConfigItem[],
): App.Global.Menu[] {
  const { SvgIconVNode } = useSvgIcon();
  const path = getRoutePath(CUBE_DYNAMIC_SUB_ROUTE) as RouteMap[RouteKey];

  return menus
    .map((menu) => {
      if (menu.key !== 'cube') {
        return menu;
      }

      const children: App.Global.Menu[] = systems.map((s) => ({
        key: `${CUBE_DYNAMIC_SUB_ROUTE}--${s.id}`,
        label: s.name,
        i18nKey: null,
        routeKey: CUBE_DYNAMIC_SUB_ROUTE,
        routePath: path,
        routeQuery: {
          systemId: String(s.id),
          tabTitle: encodeURIComponent(s.name),
        },
        icon: SvgIconVNode({ localIcon: 'menu-cube-dynamic-system', fontSize: 20 }),
      }));

      return { ...menu, children };
    })
    .filter((menu) => !(menu.key === 'cube' && !menu.children?.length));
}

/** 在菜单树中按键查找菜单项（含 cube 动态子菜单 `routeKey--id`） */
export function findMenuByKey(menus: App.Global.Menu[], key: string): App.Global.Menu | null {
  for (const m of menus) {
    if (m.key === key) return m;
    if (m.children?.length) {
      const found = findMenuByKey(m.children, key);
      if (found) return found;
    }
  }
  return null;
}

/** 侧栏选中项：带 `systemId` 的菜单使用 `routeName--id` */
export function routeMenuKeyFromRoute(route: RouteLocationNormalizedLoaded): string {
  const name = route.name as string;
  if (name === CUBE_DYNAMIC_SUB_ROUTE) {
    const sid = route.query.systemId;
    if (sid !== null && sid !== undefined && String(sid) !== '') {
      return `${CUBE_DYNAMIC_SUB_ROUTE}--${sid}`;
    }
  }
  if (name === 'hardsys_view') {
    const hsid = route.query.systemId;
    if (hsid !== null && hsid !== undefined && String(hsid) !== '') {
      return `hardsys_view--${hsid}`;
    }
  }
  if (name === 'hardsys_preview') {
    const hsid = route.query.systemId;
    if (hsid !== null && hsid !== undefined && String(hsid) !== '') {
      return `hardsys_view--${hsid}`;
    }
  }
  const { hideInMenu, activeMenu } = route.meta;
  return ((hideInMenu ? activeMenu : name) || name) as string;
}

function menuKeyMatchesRoute(route: RouteLocationNormalizedLoaded, menuKey: string): boolean {
  const name = route.name as string;
  if (menuKey === name) return true;
  const sid = route.query.systemId;
  if (sid !== null && sid !== undefined && String(sid) !== '' && menuKey === `${name}--${sid}`)
    return true;
  return false;
}

/** 菜单 `index` 若为 `routeName--数字`，解析为路由名与 query（给 cube 动态子菜单等使用） */
export function parseCompositeMenuNavigationKey(
  key: string,
): { routeKey: RouteKey; query: Record<string, string> } | null {
  const sep = '--';
  const i = key.lastIndexOf(sep);
  if (i <= 0) return null;
  const routeKeyStr = key.slice(0, i);
  const idStr = key.slice(i + sep.length);
  if (!/^\d+$/.test(idStr)) return null;
  const routeKey = routeKeyStr as RouteKey;
  if (getRoutePath(routeKey) === undefined) return null;
  return { routeKey, query: { systemId: idStr } };
}

/**
 * Update locale of global menus
 *
 * @param menus
 */
export function updateLocaleOfGlobalMenus(menus: App.Global.Menu[]) {
  const result: App.Global.Menu[] = [];

  menus.forEach((menu) => {
    const { i18nKey, label, children } = menu;

    const newLabel = i18nKey ? $t(i18nKey) : label;

    const newMenu: App.Global.Menu = {
      ...menu,
      label: newLabel,
    };

    if (children?.length) {
      newMenu.children = updateLocaleOfGlobalMenus(children);
    }

    result.push(newMenu);
  });

  return result;
}

/**
 * Get global menu by route
 *
 * @param route
 */
function getGlobalMenuByBaseRoute(route: RouteLocationNormalizedLoaded | ElegantConstRoute) {
  const { SvgIconVNode } = useSvgIcon();

  const { name, path } = route;
  const { title, i18nKey, localIcon, iconFontSize } = route.meta ?? {};

  const label = i18nKey ? $t(i18nKey) : title!;

  const menu: App.Global.Menu = {
    key: name as string,
    label,
    i18nKey,
    routeKey: name as RouteKey,
    routePath: path as RouteMap[RouteKey],
    icon: SvgIconVNode({
      localIcon: resolveLocalMenuIcon(undefined, localIcon),
      fontSize: iconFontSize || 20,
    }),
  };

  return menu;
}

/**
 * Get cache route names
 *
 * @param routes Vue routes (two levels)
 */
export function getCacheRouteNames(routes: RouteRecordRaw[]) {
  const cacheNames: LastLevelRouteKey[] = [];

  routes.forEach((route) => {
    // only get last two level route, which has component
    route.children?.forEach((child) => {
      if (child.component && child.meta?.keepAlive) {
        cacheNames.push(child.name as LastLevelRouteKey);
      }
    });
  });

  return cacheNames;
}

/**
 * Is route exist by route name
 *
 * @param routeName
 * @param routes
 */
export function isRouteExistByRouteName(routeName: RouteKey, routes: ElegantConstRoute[]) {
  return routes.some((route) => recursiveGetIsRouteExistByRouteName(route, routeName));
}

/**
 * Recursive get is route exist by route name
 *
 * @param route
 * @param routeName
 */
function recursiveGetIsRouteExistByRouteName(route: ElegantConstRoute, routeName: RouteKey) {
  let isExist = route.name === routeName;

  if (isExist) {
    return true;
  }

  if (route.children && route.children.length) {
    isExist = route.children.some((item) => recursiveGetIsRouteExistByRouteName(item, routeName));
  }

  return isExist;
}

/**
 * Get selected menu key path
 *
 * @param selectedKey
 * @param menus
 */
export function getSelectedMenuKeyPathByKey(selectedKey: string, menus: App.Global.Menu[]) {
  const keyPath: string[] = [];

  menus.some((menu) => {
    const path = findMenuPath(selectedKey, menu);

    const find = Boolean(path?.length);

    if (find) {
      keyPath.push(...path!);
    }

    return find;
  });

  return keyPath;
}

/**
 * Find menu path
 *
 * @param targetKey Target menu key
 * @param menu Menu
 */
function findMenuPath(targetKey: string, menu: App.Global.Menu): string[] | null {
  const path: string[] = [];

  function dfs(item: App.Global.Menu): boolean {
    path.push(item.key);

    if (item.key === targetKey) {
      return true;
    }

    if (item.children) {
      for (const child of item.children) {
        if (dfs(child)) {
          return true;
        }
      }
    }

    path.pop();

    return false;
  }

  if (dfs(menu)) {
    return path;
  }

  return null;
}

/**
 * Transform menu to breadcrumb
 *
 * @param menu
 */
function transformMenuToBreadcrumb(menu: App.Global.Menu) {
  const { children, ...rest } = menu;

  const breadcrumb: App.Global.Breadcrumb = {
    ...rest,
  };

  if (children?.length) {
    breadcrumb.options = children.map(transformMenuToBreadcrumb);
  }

  return breadcrumb;
}

/**
 * Get breadcrumbs by route
 *
 * @param route
 * @param menus
 */
export function getBreadcrumbsByRoute(
  route: RouteLocationNormalizedLoaded,
  menus: App.Global.Menu[],
): App.Global.Breadcrumb[] {
  const key = route.name as string;
  const activeKey = route.meta?.activeMenu;

  for (const menu of menus) {
    if (menuKeyMatchesRoute(route, menu.key)) {
      return [transformMenuToBreadcrumb(menu)];
    }

    if (menu.key === activeKey) {
      const ROUTE_DEGREE_SPLITTER = '_';

      const parentKey = key.split(ROUTE_DEGREE_SPLITTER).slice(0, -1).join(ROUTE_DEGREE_SPLITTER);

      const breadcrumbMenu = getGlobalMenuByBaseRoute(route);
      if (parentKey !== activeKey) {
        return [transformMenuToBreadcrumb(breadcrumbMenu)];
      }

      return [transformMenuToBreadcrumb(menu), transformMenuToBreadcrumb(breadcrumbMenu)];
    }

    if (menu.children?.length) {
      const result = getBreadcrumbsByRoute(route, menu.children);
      if (result.length > 0) {
        return [transformMenuToBreadcrumb(menu), ...result];
      }
    }
  }

  return [];
}

/**
 * Transform menu to searchMenus
 *
 * @param menus - menus
 * @param treeMap
 */
export function transformMenuToSearchMenus(
  menus: App.Global.Menu[],
  treeMap: App.Global.Menu[] = [],
) {
  if (menus && menus.length === 0) return [];
  return menus.reduce((acc, cur) => {
    if (!cur.children) {
      acc.push(cur);
    }
    if (cur.children && cur.children.length > 0) {
      transformMenuToSearchMenus(cur.children, treeMap);
    }
    return acc;
  }, treeMap);
}

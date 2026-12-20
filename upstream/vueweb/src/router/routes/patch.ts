import type { RouteMeta } from 'vue-router';
import type { ElegantConstRoute, ElegantRoute } from '@elegant-router/types';

/**
 * 模块路由 meta 补丁
 *
 * 只允许按 `name` 覆盖 meta；path/component/children 一律以 elegant 自动生成的路由骨架为准。
 */
export interface RouteMetaPatch {
  /** 必须与 elegant 自动生成的 routeKey 完全一致 */
  name: string;
  /** 合并进目标路由的 meta（浅合并，patch 字段优先） */
  meta: Partial<RouteMeta>;
}

/**
 * 把平铺的 meta 补丁递归合并进完整路由树
 *
 * - 仅覆盖 meta，不改动 path/component/children
 * - 父级与子级路由都按 name 匹配
 * - 业务补丁匹配不到基础路由时输出 warn 并跳过，不会产生重复路由
 */
export function applyRouteMetaPatches(
  routes: ElegantRoute[],
  patches: RouteMetaPatch[],
): ElegantRoute[] {
  const patchMap = new Map(patches.map((p) => [p.name, p]));
  const matchedNames = new Set<string>();

  function visit(route: ElegantConstRoute): ElegantConstRoute {
    const patch = patchMap.get(route.name);
    if (patch) matchedNames.add(route.name);

    const merged: ElegantConstRoute = patch
      ? { ...route, meta: { ...route.meta, ...patch.meta } as ElegantConstRoute['meta'] }
      : { ...route };

    if (route.children?.length) {
      merged.children = route.children.map(visit);
    }

    return merged;
  }

  const result = routes.map(visit) as ElegantRoute[];

  patches.forEach((p) => {
    if (!matchedNames.has(p.name)) {
      // eslint-disable-next-line no-console -- 提示模块补丁 name 与路由骨架不一致
      console.warn(`[router] meta 补丁 "${p.name}" 未匹配到任何基础路由，已跳过`);
    }
  });

  return result;
}

/** 必须使用 blank 布局的框架级单页路由（登录页、内置异常页、微信绑定回调） */
const BLANK_LAYOUT_ROUTE_NAMES = new Set([
  'custom-page-studio',
  'delegate-enter', // jdy2-partner-F: blank layout
  'support-enter', // jdy2-admin: Y3 blank layout
  'survey-editor',
  'hardsys-studio',
  'report-view',
  'weboffice',
  'ai-studio',
  'ai-insight',
  'login',
  '403',
  '404',
  '500',
  'wechat-bind-callback',
  'wechat-member-bind-callback',
  'weixin-oa-bind-callback',
  'login-wechat-callback',
]);

/** 数据工厂设计器：从业务模块子路由提升为独立全屏页（无侧栏/顶栏/页签） */
const DATA_FACTORY_DESIGNER_CHILD_NAME = 'basic-settings_data-factory-designer';
/**
 * 顶层路由名不能含 `_`，否则 elegant transform 无法识别为 layout.blank$view 单层路由。
 * 组件仍复用 view.basic-settings_data-factory-designer。
 */
const DATA_FACTORY_DESIGNER_STANDALONE_NAME = 'data-factory-designer';

const LOGIN_WECHAT_CALLBACK_CHILD_NAME = 'login_wechat-callback';

/**
 * 将数据工厂设计器从 `basic-settings` 子路由提升为顶层 blank 布局路由。
 * 新建数据流在新标签页打开时占满浏览器可视区域，效果类似独立全屏设计器。
 */
export function applyDataFactoryDesignerBlankRoute(routes: ElegantRoute[]): ElegantRoute[] {
  let designerRoute: ElegantConstRoute | null = null;

  const nextRoutes = routes.map((route) => {
    if (route.name !== 'basic-settings' || !route.children?.length) {
      return { ...route };
    }

    const children = route.children.filter((child) => {
      if (child.name === DATA_FACTORY_DESIGNER_CHILD_NAME) {
        designerRoute = { ...child };
        return false;
      }
      return true;
    });

    return { ...route, children };
  });

  if (!designerRoute) {
    return routes;
  }

  const standaloneDesigner: ElegantConstRoute = {
    ...designerRoute,
    name: DATA_FACTORY_DESIGNER_STANDALONE_NAME,
    component: `layout.blank$view.${DATA_FACTORY_DESIGNER_CHILD_NAME}`,
    meta: {
      ...designerRoute.meta,
      title: DATA_FACTORY_DESIGNER_STANDALONE_NAME,
      i18nKey: 'route.basic-settings_data-factory-designer',
    },
  };

  return [...nextRoutes, standaloneDesigner] as ElegantRoute[];
}

/**
 * 将登录页微信 OAuth 回调子路由从 login 中剥离，并把 login 修正为 blank 单层路由。
 * 回调页本身由 frameworkCustomRoutes（login-wechat-callback.ts）注册，避免守卫误判为需登录页。
 */
export function applyLoginWechatCallbackBlankRoute(routes: ElegantRoute[]): ElegantRoute[] {
  return routes.map((route) => {
    if (route.name !== 'login' || !route.children?.length) {
      return { ...route };
    }

    const loginRoute = route as ElegantConstRoute & { children: ElegantConstRoute[] };
    const { children: originChildren, ...loginRest } = loginRoute;

    const remainingChildren = originChildren.filter(
      (child) => child.name !== LOGIN_WECHAT_CALLBACK_CHILD_NAME,
    );

    const nextLogin = {
      ...loginRest,
      component: 'layout.blank$view.login',
    } as ElegantConstRoute;

    if (remainingChildren.length > 0) {
      (nextLogin as ElegantConstRoute & { children: ElegantConstRoute[] }).children =
        remainingChildren;
    }

    return nextLogin;
  }) as ElegantRoute[];
}

/**
 * 全量重生后 elegant 默认给单页路由分配 base 布局；在此修正为 blank，避免手改 generated 文件。
 */
/**
 * 移除 elegant 自动生成的 share 模块路由，改由 frameworkCustomRoutes（share-form）提供 blank 布局分享页。
 */
export function applyShareFormStandaloneRoute(routes: ElegantRoute[]): ElegantRoute[] {
  return routes.filter((route) => route.name !== 'share');
}

export function applyFrameworkBlankLayout(routes: ElegantRoute[]): ElegantRoute[] {
  function visit(route: ElegantConstRoute): ElegantConstRoute {
    let next: ElegantConstRoute = { ...route };

    if (
      BLANK_LAYOUT_ROUTE_NAMES.has(route.name) &&
      typeof route.component === 'string' &&
      route.component.startsWith('layout.base$')
    ) {
      next = {
        ...next,
        component: route.component.replace('layout.base$', 'layout.blank$'),
      };
    }

    if (route.children?.length) {
      next.children = route.children.map(visit);
    }

    return next;
  }

  return routes.map(visit) as ElegantRoute[];
}

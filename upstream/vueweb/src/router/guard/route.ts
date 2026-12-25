import type {
  NavigationGuardNext,
  RouteLocationNormalized,
  RouteLocationRaw,
  Router,
} from 'vue-router';
import type { RouteKey, RoutePath } from '@elegant-router/types';
import { useRouteStore } from '@/store/modules/route';
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';
import { menuFailedRedirect } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider
import { decideRouteAccess } from '../server-menu-access';

/** 微信 OAuth 扫码回调路径（iframe 内跳转，须免登录直达，不可重定向到 /login） */
const WECHAT_OAUTH_CALLBACK_PATHS = new Set([
  '/login/wechat-callback',
  '/user-center/wechat-bind-callback',
  '/user-center/wechat-member-bind-callback',
  '/user-center/weixin-oa-bind-callback',
]);

function isWechatOAuthCallbackPath(path: string): boolean {
  return WECHAT_OAUTH_CALLBACK_PATHS.has(path);
}

/**
 * create route guard
 *
 * @param router router instance
 */
export function createRouteGuard(router: Router) {
  router.beforeEach(async (to, from, next) => {
    const location = await initRoute(to);

    if (location) {
      next(location);
      return;
    }

    const rootRoute: RouteKey = 'root';
    const loginRoute: RouteKey = 'login';

    const isLogin = Boolean(localStg.get('token'));
    const needLogin = !to.meta.constant;

    // Already logged in on login page → workbench (do not honor stale ?redirect=)
    if (to.name === loginRoute && isLogin) {
      next({ name: rootRoute });
      return;
    }

    // if the route does not need login, then it is allowed to access directly
    if (!needLogin) {
      handleRouteSwitch(to, from, next);
      return;
    }

    // Need login but not logged in → login without carrying the previous page
    if (!isLogin) {
      next({ name: loginRoute });
      return;
    }

    const authStore = useAuthStore();
    const routeStore = useRouteStore();
    const accessInput = {
      routeName: typeof to.name === 'string' ? to.name : '',
      isConstant: Boolean(to.meta.constant),
      requiresServerMenu: Boolean(to.meta.requiresServerMenu),
      requiresWechatService: Boolean(to.meta.requiresWechatService),
      activeMenu: typeof to.meta.activeMenu === 'string' ? to.meta.activeMenu : '',
      isLogin,
      mustChangePassword: Boolean(authStore.userInfo.mustChangePassword),
      wechatResolved: false,
      wechatAccess: null as 'edit' | 'none' | null,
      menuGranted: (key: string) => routeStore.hasAuthoritativeMenuRoute(key),
    };

    let decision = decideRouteAccess(accessInput);
    if (decision.kind === 'need-wechat') {
      decision = decideRouteAccess({
        ...accessInput,
        wechatResolved: true,
        wechatAccess: await authStore.refreshWechatServiceAccess(),
      });
    }

    if (decision.kind === 'next') {
      if (to.meta.requiresFormDesignerMaintain) {
        const access = await authStore.refreshFormDesignerMaintainAccess();
        if (access !== 'edit') {
          next({ name: '403' });
          return;
        }
      }
      handleRouteSwitch(to, from, next);
      return;
    }

    if (decision.kind === 'redirect') {
      // jdy2-partner-sider: 菜单没取到时照样不放行，但要说清是没加载出来，不能说成没权限 / 没入驻
      const menuFailed = menuFailedRedirect(decision, routeStore.menuLoadState, to);
      if (menuFailed) {
        next(menuFailed);
        return;
      }
      next(
        decision.query ? { name: decision.name, query: decision.query } : { name: decision.name },
      );
      return;
    }

    next({ name: '403' });
  });
}

/**
 * initialize route
 *
 * @param to to route
 */
async function initRoute(to: RouteLocationNormalized): Promise<RouteLocationRaw | null> {
  const routeStore = useRouteStore();

  const notFoundRoute: RouteKey = 'not-found';
  const isNotFoundRoute = to.name === notFoundRoute;

  // if the constant route is not initialized, then initialize the constant route
  if (!routeStore.isInitConstantRoute) {
    await routeStore.initConstantRoute();

    // the route is captured by the "not-found" route because the constant route is not initialized
    // after the constant route is initialized, redirect to the original route
    const path = to.fullPath;
    const location: RouteLocationRaw = {
      path,
      replace: true,
      query: to.query,
      hash: to.hash,
    };

    return location;
  }

  const isLogin = Boolean(localStg.get('token'));

  if (!isLogin) {
    // 微信扫码 OAuth 回调在 iframe 内加载，必须放行，否则会嵌套渲染整页登录
    if (isWechatOAuthCallbackPath(to.path)) {
      routeStore.onRouteSwitchWhenNotLoggedIn();
      return null;
    }

    // if the user is not logged in and the route is a constant route but not the "not-found" route, then it is allowed to access.
    if (to.meta.constant && !isNotFoundRoute) {
      routeStore.onRouteSwitchWhenNotLoggedIn();

      return null;
    }

    // Not logged in → login page; post-login always goes to workbench (no redirect query)
    const loginRoute: RouteKey = 'login';

    return {
      name: loginRoute,
    };
  }

  if (!routeStore.isInitAuthRoute) {
    // initialize the auth route
    await routeStore.initAuthRoute();

    // the route is captured by the "not-found" route because the auth route is not initialized
    // after the auth route is initialized, redirect to the original route
    if (isNotFoundRoute) {
      const rootRoute: RouteKey = 'root';
      const path = to.redirectedFrom?.name === rootRoute ? '/' : to.fullPath;

      const location: RouteLocationRaw = {
        path,
        replace: true,
        query: to.query,
        hash: to.hash,
      };

      return location;
    }
  }

  routeStore.onRouteSwitchWhenLoggedIn();

  // the auth route is initialized
  // it is not the "not-found" route, then it is allowed to access
  if (!isNotFoundRoute) {
    return null;
  }

  // it is captured by the "not-found" route, then check whether the route exists in app config
  const exist = await routeStore.getIsAuthRouteExist(to.path as RoutePath);

  if (exist) {
    // Re-resolve after dynamic addRoute; avoid treating as forbidden.
    return {
      path: to.fullPath,
      replace: true,
      query: to.query,
      hash: to.hash,
    };
  }

  return null;
}

function handleRouteSwitch(
  to: RouteLocationNormalized,
  from: RouteLocationNormalized,
  next: NavigationGuardNext,
) {
  // route with href
  if (to.meta.href) {
    window.open(to.meta.href, '_blank');

    next({ path: from.fullPath, replace: true, query: from.query, hash: from.hash });

    return;
  }

  next();
}

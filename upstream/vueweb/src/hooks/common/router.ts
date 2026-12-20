import { useRouter } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import type { RouteKey } from '@elegant-router/types';
import { router as globalRouter } from '@/router';

/**
 * Router push
 *
 * Jump to the specified route, it can replace function router.push
 *
 * @param inSetup Whether is in vue script setup
 */
export function useRouterPush(inSetup = true) {
  const router = inSetup ? useRouter() : globalRouter;
  const route = globalRouter.currentRoute;

  const routerPush = router.push;

  const routerBack = router.back;

  interface RouterPushOptions {
    query?: Record<string, string>;
    params?: Record<string, string>;
  }

  async function routerPushByKey(key: RouteKey, options?: RouterPushOptions) {
    const { query, params } = options || {};

    const routeLocation: RouteLocationRaw = {
      name: key,
    };

    if (Object.keys(query || {}).length) {
      routeLocation.query = query;
    }

    if (Object.keys(params || {}).length) {
      routeLocation.params = params;
    }

    return routerPush(routeLocation);
  }

  function routerPushByKeyWithMetaQuery(key: RouteKey) {
    const allRoutes = router.getRoutes();
    const meta = allRoutes.find((item) => item.name === key)?.meta || null;

    const query: Record<string, string> = {};

    meta?.query?.forEach((item) => {
      query[item.key] = item.value;
    });

    return routerPushByKey(key, { query });
  }

  /**
   * Navigate to login page
   *
   * @param loginModule The login module
   * @param redirectUrl Optional post-login path. Omit to land on workbench after login
   *   (logout / session end should not pass a redirect).
   */
  async function toLogin(loginModule?: UnionKey.LoginModule, redirectUrl?: string) {
    const module = loginModule || 'pwd-login';

    const options: RouterPushOptions = {
      params: {
        module,
      },
    };

    const redirect = redirectUrl?.trim();
    if (redirect && !redirect.includes('/login')) {
      options.query = {
        redirect,
      };
    }

    return routerPushByKey('login', options);
  }

  /**
   * Redirect from login
   *
   * @param [needRedirect=true] Whether to honor `?redirect=` after login. Default is `true`.
   *   Callers that always want the workbench should pass `false`.
   */
  async function redirectFromLogin(needRedirect = true) {
    const redirect = route.value.query?.redirect as string | undefined;
    const normalizedRedirect = redirect?.trim();

    if (needRedirect && normalizedRedirect && !normalizedRedirect.includes('/login')) {
      await routerPush(normalizedRedirect);
      return;
    }

    await routerPush({ name: 'root', replace: true });
  }

  return {
    routerPush,
    routerBack,
    routerPushByKey,
    routerPushByKeyWithMetaQuery,
    toLogin,
    redirectFromLogin,
  };
}

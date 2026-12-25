import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { syncExtFromMenu } from '@/utils/ext-name';
import { isUserMenuPayload } from '@/router/server-menu-access';
import { request } from '../request';
import { getAuthorization } from '../request/shared';

/**
 * get user menu config
 *
 * 后端 /api/v1/users/menu 返回裸数据格式 { menus: [...] }
 * 不走全局 transform/isBackendSuccess，需要单独处理
 */
export async function fetchGetUserMenu(signal?: AbortSignal): Promise<{
  data: App.Menu.Config | null;
  error: unknown;
}> {
  try {
    const baseURL = getServiceBaseURL();
    const Authorization = getAuthorization();

    const response = await axios.get<App.Menu.Config>(`${baseURL}/api/v1/users/menu`, {
      headers: Authorization ? { Authorization } : undefined,
      signal,
    });

    if (!isUserMenuPayload(response.data)) {
      return { data: null, error: new Error('menu response is invalid') };
    }

    syncExtFromMenu((response.data as App.Menu.Config).menus);
    return { data: response.data as App.Menu.Config, error: null };
  } catch (error) {
    return { data: null, error };
  }
}

/** get constant routes */
export function fetchGetConstantRoutes() {
  return request<Api.Route.MenuRoute[]>({ url: '/route/getConstantRoutes' });
}

/** get user routes */
export function fetchGetUserRoutes() {
  return request<Api.Route.UserRoute>({ url: '/route/getUserRoutes' });
}

/**
 * whether the route is exist
 *
 * @param routeName route name
 */
export function fetchIsRouteExist(routeName: string) {
  return request<boolean>({ url: '/route/isRouteExist', params: { routeName } });
}

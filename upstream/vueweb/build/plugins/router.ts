import type { RouteMeta } from 'vue-router';
import ElegantVueRouter from '@elegant-router/vue/vite';
import type { RouteKey } from '@elegant-router/types';

export function setupElegantRouter() {
  return ElegantVueRouter({
    pageExcludePatterns: [
      '**/components/**',
      '**/cube/system-manage/pages/**',
      '**/column-config/publish-form/**',
    ],
    layouts: {
      base: 'src/layouts/base-layout/index.vue',
      blank: 'src/layouts/blank-layout/index.vue'
    },
    customRoutes: {
      names: [
        'exception_403',
        'exception_404',
        'exception_500',
        'data-factory-designer',
        'share-form',
      ]
    },
    routePathTransformer(routeName, routePath) {
      const key = routeName as RouteKey;

      if (key === 'login') {
        const modules: UnionKey.LoginModule[] = ['pwd-login', 'code-login', 'register', 'reset-pwd'];

        const moduleReg = modules.join('|');

        return `/login/:module(${moduleReg})?`;
      }

      if (key === 'data-factory-designer') {
        return '/basic-settings/data-factory/designer';
      }

      if (key === 'share-form') {
        return '/share/form/:token';
      }

      return routePath;
    },
    onRouteMetaGen(routeName) {
      const key = routeName as RouteKey;

      // 骨架 meta 仅 title/i18nKey；业务 meta（icon/order/hideInMenu/constant 等）由 views/*/routes.ts 补丁维护
      const frameworkConstantRoutes: RouteKey[] = ['403', '404', '500'];

      const meta: Partial<RouteMeta> = {
        title: key,
        i18nKey: `route.${key}` as App.I18n.I18nKey
      };

      if (frameworkConstantRoutes.includes(key)) {
        meta.constant = true;
      }

      return meta;
    }
  });
}

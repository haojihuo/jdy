import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 登录模块 meta 补丁
 *
 * 路由骨架（/login/:module 动态 path、layout.blank、懒加载组件）由 elegant 根据 src/views/login 自动生成。
 *
 * - constant: true → 免登录访问（等价 requiresAuth: false）
 * - hideInMenu: true → 不出现在菜单（等价 hidden: true）
 * - 标题由 i18n `route.login` 提供
 */
export const loginRoutePatches: RouteMetaPatch[] = [
  {
    name: 'login',
    meta: {
      constant: true,
      hideInMenu: true,
    },
  },
];

export default loginRoutePatches;

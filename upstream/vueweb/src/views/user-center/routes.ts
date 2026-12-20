import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 用户中心模块 meta 补丁
 *
 * 路由骨架由 elegant 根据 src/views/user-center 自动生成。
 * 头像下拉入口页面均隐藏侧栏菜单。
 *
 */
export const userCenterRoutePatches: RouteMetaPatch[] = [
  {
    name: 'user-center',
    meta: {
      hideInMenu: true,
    },
  },
  {
    name: 'user-center_personal-center',
    meta: {
      hideInMenu: true,
    },
  },
  {
    name: 'user-center_admin-backend',
    meta: {
      hideInMenu: true,
    },
  },
  {
    name: 'user-center_wechat-service',
    meta: {
      hideInMenu: true,
      requiresWechatService: true,
    },
  },
  {
    name: 'user-center_enterprise-cert',
    meta: {
      hideInMenu: true,
    },
  },
  {
    name: 'user-center_change-password',
    meta: {
      hideInMenu: true,
    },
  },
];

export default userCenterRoutePatches;

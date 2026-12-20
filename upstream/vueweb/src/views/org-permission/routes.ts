import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 组织权限模块 meta 补丁
 *
 * 路由骨架由 elegant 根据 src/views/org-permission 自动生成。
 */
export const orgPermissionRoutePatches: RouteMetaPatch[] = [
  {
    name: 'org-permission',
    meta: {
      localIcon: 'menu-org-permission',
    },
  },
  {
    name: 'org-permission_internal-org',
    meta: {
      localIcon: 'menu-internal-org',
      requiresServerMenu: true,
    },
  },
  {
    name: 'org-permission_system-manage',
    meta: {
      localIcon: 'menu-system-manage',
      requiresServerMenu: true,
    },
  },
  {
    name: 'org-permission_admin-permission',
    meta: {
      localIcon: 'menu-admin-permission',
      requiresServerMenu: true,
    },
  },
  {
    name: 'org-permission_member-menu',
    meta: {
      localIcon: 'menu-admin-permission',
      // 产品规划暂未上线：隐藏侧栏入口（页面与接口仍保留）
      hideInMenu: true,
    },
  },
  {
    name: 'org-permission_external-org',
    meta: {
      localIcon: 'menu-external-org',
      hideInMenu: true,
    },
  },
  {
    name: 'org-permission_external-permission',
    meta: {
      localIcon: 'menu-external-permission',
      hideInMenu: true,
    },
  },
];

export default orgPermissionRoutePatches;

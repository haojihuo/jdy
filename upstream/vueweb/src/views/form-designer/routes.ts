import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 表单设计器模块 meta 补丁
 *
 * 独立路由只跟随基础设置中的系统设置权限，不跟随更宽的父菜单。
 */
export const formDesignerRoutePatches: RouteMetaPatch[] = [
  {
    name: 'form-designer',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
      requiresFormDesignerMaintain: true,
    },
  },
];

export default formDesignerRoutePatches;

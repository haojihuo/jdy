import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 基础设置模块 meta 补丁
 *
 * 路由骨架（path/component/children）由 elegant 根据 src/views 自动生成，这里只补充 icon/order 等展示信息。
 */
export const basicSettingsRoutePatches: RouteMetaPatch[] = [
  {
    name: 'basic-settings',
    meta: {
      localIcon: 'menu-basic-settings',
    },
  },
  {
    name: 'basic-settings_cube-system',
    meta: {
      localIcon: 'menu-cube-system',
      requiresServerMenu: true,
      requiresFormDesignerMaintain: true,
    },
  },
  {
    name: 'basic-settings_approval-flow',
    meta: {
      localIcon: 'menu-approval-flow',
      requiresServerMenu: true,
    },
  },
  {
    name: 'basic-settings_data-factory',
    meta: {
      localIcon: 'menu-data-factory',
      order: 5,
      requiresServerMenu: true,
    },
  },
  {
    name: 'data-factory-designer',
    meta: {
      hideInMenu: true,
      multiTab: false,
      activeMenu: 'basic-settings_data-factory',
      requiresServerMenu: true,
    },
  },
  {
    name: 'basic-settings_message-push',
    meta: {
      localIcon: 'menu-message-push',
      requiresServerMenu: true,
    },
  },
  {
    name: 'basic-settings_qr-code',
    meta: {
      localIcon: 'menu-qr-code',
      // 切顶部页签时保活 iframe，避免每次重建并重新握手 Token
      keepAlive: true,
      requiresServerMenu: true,
    },
  },
  {
    name: 'basic-settings_approval-flow-designer',
    meta: {
      hideInMenu: true,
      multiTab: false,
      activeMenu: 'basic-settings_approval-flow',
      requiresServerMenu: true,
    },
  },
];

export default basicSettingsRoutePatches;

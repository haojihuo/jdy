import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 消息服务 meta 补丁。
 * 消息中心从顶栏进入，不按基础设置授权。
 * 推送管理和推送设置只跟随基础设置里的消息推送叶子权限。
 */
export const messageServiceRoutePatches: RouteMetaPatch[] = [
  {
    name: 'message-service_push-manage',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_message-push',
      requiresServerMenu: true,
    },
  },
  {
    name: 'message-service_push-setting',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_message-push',
      requiresServerMenu: true,
    },
  },
];

export default messageServiceRoutePatches;

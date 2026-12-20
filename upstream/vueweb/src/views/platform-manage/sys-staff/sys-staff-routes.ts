import type { RouteMetaPatch } from '@/router/routes/patch';
import { STAFF_PAGE } from './components/staff-view';

/**
 * 平台后台 Y1：「员工与角色」的路由 meta（由 overlay/patches.d/92-ops-staff-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/platform-manage/sys-staff 自动生成；菜单由网关 InjectOpsStaffMenu 只对平台企业超管 / 管理员下发，
 * requiresServerMenu 让没下发的人直接输地址也进不来。中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 */
export const opsStaffRoutePatches: RouteMetaPatch[] = [
  { name: STAFF_PAGE.routeKey, meta: { title: STAFF_PAGE.title, i18nKey: null, localIcon: STAFF_PAGE.localIcon, requiresServerMenu: true } },
];

export default opsStaffRoutePatches;

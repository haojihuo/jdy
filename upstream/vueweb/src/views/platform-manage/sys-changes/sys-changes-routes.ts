import type { RouteMetaPatch } from '@/router/routes/patch';
import { CHANGES_PAGE } from './components/change-view';

/**
 * 平台后台 Y5：「配置变更单」的路由 meta（由 overlay/patches.d/95-config-changes-fe.mjs 合并进 router/routes/index.ts）。
 * 路由骨架由 elegant 按 views/platform-manage/sys-changes 自动生成；菜单由网关 InjectConfigChangesMenu 只对平台企业超管 / 管理员下发，
 * requiresServerMenu 让没下发的人直接输地址也进不来。中文 title + i18nKey: null（overlay 惯例，不改 locale 文件）。
 */
export const configChangesRoutePatches: RouteMetaPatch[] = [
  { name: CHANGES_PAGE.routeKey, meta: { title: CHANGES_PAGE.title, i18nKey: null, localIcon: CHANGES_PAGE.localIcon, requiresServerMenu: true } },
];

export default configChangesRoutePatches;

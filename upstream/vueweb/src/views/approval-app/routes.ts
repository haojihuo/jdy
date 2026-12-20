import type { RouteMetaPatch } from '@/router/routes/patch';

/** 审批应用：从首页入口进入，默认不在侧栏展示 */
export const approvalAppRoutePatches: RouteMetaPatch[] = [
  {
    name: 'approval-app',
    meta: {
      hideInMenu: true,
      constant: false,
    },
  },
  {
    name: 'approval-app_todo',
    meta: { hideInMenu: true, multiTab: true },
  },
  {
    name: 'approval-app_todo-detail',
    meta: { hideInMenu: true, multiTab: true, activeMenu: 'approval-app_todo' },
  },
  {
    name: 'approval-app_initiated',
    meta: { hideInMenu: true, multiTab: true },
  },
  {
    name: 'approval-app_initiated-detail',
    meta: { hideInMenu: true, multiTab: true, activeMenu: 'approval-app_initiated' },
  },
  {
    name: 'approval-app_done',
    meta: { hideInMenu: true, multiTab: true },
  },
  {
    name: 'approval-app_done-detail',
    meta: { hideInMenu: true, multiTab: true, activeMenu: 'approval-app_done' },
  },
  {
    name: 'approval-app_cc',
    meta: { hideInMenu: true, multiTab: true },
  },
  {
    name: 'approval-app_cc-detail',
    meta: { hideInMenu: true, multiTab: true, activeMenu: 'approval-app_cc' },
  },
];

export default approvalAppRoutePatches;

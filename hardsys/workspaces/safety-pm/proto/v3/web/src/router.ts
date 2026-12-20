/** 路由（程序按原型规格生成）：hash 模式；meta.permission 对应 hardsys.json permissions[].key，没权限跳 /403。 */
import { createRouter, createWebHashHistory, type RouteRecordRaw } from 'vue-router';
import { useHsStore } from './hs';

export const routes: RouteRecordRaw[] = [
  { path: '/', redirect: '/dashboard' },
  { path: '/dashboard', name: 'dashboard', component: () => import('./pages/Dashboard.vue'), meta: { permission: 'hazard.view', title: "安全工作台" } },
  { path: '/hazard-report', name: 'hazard_report', component: () => import('./pages/HazardReport.vue'), meta: { permission: 'hazard.report', title: "隐患上报" } },
  { path: '/todo', name: 'todo', component: () => import('./pages/Todo.vue'), meta: { permission: 'todo.view', title: "我的待办" } },
  { path: '/hazards', name: 'hazards', component: () => import('./pages/Hazards.vue'), meta: { permission: 'hazard.view', title: "隐患台账" } },
  { path: '/hazards/-id', name: 'hazard_detail', component: () => import('./pages/HazardDetail.vue'), meta: { permission: 'hazard.view', title: "隐患详情" } },
  { path: '/stats', name: 'stats', component: () => import('./pages/Stats.vue'), meta: { permission: 'dashboard.view', title: "统计看板" } },
  { path: '/worktickets', name: 'worktickets', component: () => import('./pages/Worktickets.vue'), meta: { permission: 'workticket.view', title: "作业票管理" } },
  { path: '/settings', name: 'settings', component: () => import('./pages/Settings.vue'), meta: { permission: 'settings.manage', title: "基础设置" } },
  { path: '/403', name: 'forbidden', component: () => import('./pages/Forbidden.vue') },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({ history: createWebHashHistory(), routes });

router.beforeEach((to) => {
  const need = to.meta.permission as string | undefined;
  if (!need) return true;
  const store = useHsStore();
  if (need.split('|').some((p) => store.can(p))) return true;
  // 原型模式切角色后当前页没权限：回第一个能进的菜单，而不是 403
  const fallback = store.menus[0]?.path;
  return fallback && fallback !== to.path ? fallback : { name: 'forbidden', query: { need } };
});

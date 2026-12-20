/** 路由（程序按原型规格生成）：hash 模式；meta.permission 对应 hardsys.json permissions[].key，没权限跳 /403。 */
import { createRouter, createWebHashHistory, type RouteRecordRaw } from 'vue-router';
import { useHsStore } from './hs';

export const routes: RouteRecordRaw[] = [
  { path: '/', redirect: '/dashboard' },
  { path: '/dashboard', name: 'dashboard', component: () => import('./pages/Dashboard.vue'), meta: { permission: 'hazard.view', title: "安全工作台" } },
  { path: '/risks', name: 'risks', component: () => import('./pages/Risks.vue'), meta: { permission: 'risk.edit', title: "风险管控" } },
  { path: '/inspections', name: 'inspections', component: () => import('./pages/Inspections.vue'), meta: { permission: 'task.exec', title: "排查管理" } },
  { path: '/hazards', name: 'hazards', component: () => import('./pages/Hazards.vue'), meta: { permission: 'hazard.view', title: "隐患管理" } },
  { path: '/permits', name: 'permits', component: () => import('./pages/Permits.vue'), meta: { permission: 'permit.apply', title: "作业票" } },
  { path: '/equipment', name: 'equipment', component: () => import('./pages/Equipment.vue'), meta: { permission: 'equip.maint', title: "设备管理" } },
  { path: '/training', name: 'training', component: () => import('./pages/Training.vue'), meta: { permission: 'hazard.view', title: "培训管理" } },
  { path: '/emergency', name: 'emergency', component: () => import('./pages/Emergency.vue'), meta: { permission: 'hazard.view', title: "应急管理" } },
  { path: '/accidents', name: 'accidents', component: () => import('./pages/Accidents.vue'), meta: { permission: 'hazard.view', title: "事故管理" } },
  { path: '/docs', name: 'docs', component: () => import('./pages/Docs.vue'), meta: { permission: 'hazard.view', title: "制度文档与法规库" } },
  { path: '/duty', name: 'duty', component: () => import('./pages/Duty.vue'), meta: { permission: 'hazard.view', title: "责任制与考核" } },
  { path: '/compliance', name: 'compliance', component: () => import('./pages/Compliance.vue'), meta: { permission: 'self.eval', title: "符合性核对" } },
  { path: '/reports', name: 'reports', component: () => import('./pages/Reports.vue'), meta: { permission: 'report.export', title: "统计报表" } },
  { path: '/system', name: 'system', component: () => import('./pages/System.vue'), meta: { permission: 'sys.config', title: "系统管理" } },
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

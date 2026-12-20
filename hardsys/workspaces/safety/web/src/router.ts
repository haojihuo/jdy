import { createRouter, createWebHashHistory, type RouteRecordRaw } from 'vue-router';
import { useHsStore } from './hs';

export const routes: RouteRecordRaw[] = [
  { path: '/', redirect: '/hazards' },
  { path: '/hazards', name: 'hazards', component: () => import('./pages/hazards/List.vue'), meta: { permission: 'hazard.view', title: '隐患台账' } },
  { path: '/rectify', name: 'rectify', component: () => import('./pages/hazards/Mine.vue'), meta: { permission: 'hazard.rectify', title: '我的整改' } },
  { path: '/review', name: 'review', component: () => import('./pages/hazards/Review.vue'), meta: { permission: 'hazard.review', title: '复查' } },
  { path: '/stats', name: 'stats', component: () => import('./pages/Stats.vue'), meta: { permission: 'hazard.stats', title: '统计' } },
  { path: '/403', name: 'forbidden', component: () => import('./pages/Forbidden.vue') },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({ history: createWebHashHistory(), routes });

router.beforeEach((to) => {
  const need = to.meta.permission;
  if (!need) return true;
  const store = useHsStore();
  if (need.split('|').some((p) => store.can(p))) return true;
  // 第一个能进的菜单
  const first = store.menus[0];
  return first && to.path !== first.path ? { path: first.path } : { name: 'forbidden', query: { need } };
});

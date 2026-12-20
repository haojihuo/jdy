/**
 * 路由（业务可改）：hash 模式，页面放 src/pages/**。
 * 每个路由的 meta.permission 与 hardsys.json 里的 permissions[].key 对应；没权限跳 /403。
 */
import { createRouter, createWebHashHistory, type RouteRecordRaw } from 'vue-router';
import { useHsStore } from './hs';

export const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('./pages/Home.vue') },
  { path: '/403', name: 'forbidden', component: () => import('./pages/Forbidden.vue') },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({
  history: createWebHashHistory(),
  routes,
});

router.beforeEach((to) => {
  const need = to.meta.permission as string | undefined;
  if (!need) return true;
  const store = useHsStore();
  return need.split('|').some((p) => store.can(p)) ? true : { name: 'forbidden', query: { need } };
});

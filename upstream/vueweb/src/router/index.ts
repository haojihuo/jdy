import type { App } from 'vue';
import {
  type RouterHistory,
  createMemoryHistory,
  createRouter,
  createWebHashHistory,
  createWebHistory,
} from 'vue-router';
import { createBuiltinVueRoutes } from './routes/builtin';
import { createRouterGuard } from './guard';
import { distLandRoute } from '@/views/partner-center/distribution/dist-land-route'; // jdy2-site: Q5 dist land import

// jdy2-audit: Z-169 router env —— 静态读，避免整个 env 对象进产物
const VITE_ROUTER_HISTORY_MODE = import.meta.env.VITE_ROUTER_HISTORY_MODE || 'history';
const VITE_BASE_URL = import.meta.env.VITE_BASE_URL;

const historyCreatorMap: Record<Env.RouterHistoryMode, (base?: string) => RouterHistory> = {
  hash: createWebHashHistory,
  history: createWebHistory,
  memory: createMemoryHistory,
};

export const router = createRouter({
  history: historyCreatorMap[VITE_ROUTER_HISTORY_MODE](VITE_BASE_URL),
  routes: createBuiltinVueRoutes(),
});
router.addRoute(distLandRoute); // jdy2-site: Q5 dist land route

/** Setup Vue Router */
export async function setupRouter(app: App) {
  app.use(router);
  createRouterGuard(router);
  await router.isReady();
}

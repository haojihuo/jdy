import type { RouteRecordRaw } from 'vue-router';
import { getServiceBaseURL } from '@/utils/service';
import { distLandTarget } from './components/distribution-view';

/**
 * Q5：分销链接落地（Q4 链接格式 `{LINK_BASE}/app-market/product/{product_id}?dist={code}`）。
 * 前端没有 /app-market/product/:id 页面，这里加一条免登录重定向路由（由补丁 99e 在 router/index.ts 里 addRoute）：
 *   1. 先打网关免登录口 GET /api/v1/market-public/distribution/land（记匿名点击，网关回 HttpOnly cookie jdy2_dist；
 *      登录后 touch / 下单时网关自动把 cookie 里的令牌带给 market）—— 不等结果，失败静默；
 *   2. 重定向到商品详情 /app-market/detail?code={id}&dist={code}（market 详情接口按数字 id 也能查）；
 *      已登录时详情页再调 /api/v1/market/distribution/land 直接记归因；未登录被守卫送去登录，cookie 已在。
 * 只认 16 位 [a-z0-9] 分销码和正整数商品 id；其他一律只跳详情 / 首页，不发请求。
 */
function pingPublicLand(pid: string, code: string): void {
  try {
    const base = getServiceBaseURL() || '';
    const url = `${base.replace(/\/$/, '')}/api/v1/market-public/distribution/land?dist=${encodeURIComponent(code)}&product_id=${encodeURIComponent(pid)}`;
    // keepalive：页面马上跳转也能发出去；credentials 让浏览器收下网关回的 cookie
    fetch(url, { method: 'GET', credentials: 'include', keepalive: true }).catch(() => undefined);
  } catch {
    /* ignore */
  }
}

// elegant-router 把路由名 / 路径收紧成已知键：这条是框架外的重定向路由，整体按 RouteRecordRaw 放进 addRoute
export const distLandRoute = {
  name: 'jdy2-dist-land',
  path: '/app-market/product/:id',
  redirect: ((to: { params: Record<string, unknown>; query: Record<string, unknown> }) => {
    const target = distLandTarget(to.params.id, to.query.dist);
    if (target.query.dist && target.query.code) pingPublicLand(target.query.code, target.query.dist);
    return target;
  }) as unknown as RouteRecordRaw['redirect'],
  meta: { constant: true, hideInMenu: true, title: 'dist-land' },
} as unknown as RouteRecordRaw;

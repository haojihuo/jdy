/**
 * 获取后端服务 base URL（`VITE_API_BASE_URL`）
 */
export function getServiceBaseURL() {
  // jdy2-audit: Z-170 api base —— 没配就用本站，不回退到写死的外部地址
  return import.meta.env.VITE_API_BASE_URL || (typeof window === 'undefined' ? '' : window.location.origin);
}

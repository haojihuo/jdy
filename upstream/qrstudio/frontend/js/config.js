/**
 * 仓库默认配置（可提交）。
 * 本机联调请复制 config.local.js.example → config.local.js 并改地址；
 * config.local.js 已 gitignore，不会进仓库，避免两台电脑互相踩配置。
 *
 * - useMock: true 时前端走本地 mock，不请求真实后端（看 UI / 改交互用）
 * - localBearerToken: 无宿主 iframe 时本地联调 Token（勿提交真实值）
 * - treatAsLocal: 强制按本地分流（无 Token 时仍尝试 bootstrap / 后端 local-bearer）
 * - hostAllowedOrigins: 允许的津点云宿主 Origin（postMessage）；生产务必显式配置，禁止 *
 * - allowDevHostOrigins: 额外放行 localhost / 127.0.0.1 / 局域网 Origin；仓库默认 false，仅本机 config.local.js 打开
 * - hostAuthWaitMs: iframe 内等待宿主 AUTH 的超时（超时后回退 localBearerToken）
 */
export const config = {
  apiBaseUrl: "http://127.0.0.1:18080/api/v1",
  companyId: 1,
  userId: null,
  localBearerToken: "",
  useMock: false,
  treatAsLocal: false,
  hostAllowedOrigins: [
    "http://localhost:8089",
    "http://127.0.0.1:8089"
  ],
  allowDevHostOrigins: false,
  hostAuthWaitMs: 8000,
  timeout: 15000
};

try {
  const local = await import("./config.local.js");
  Object.assign(config, local.config || {});
} catch {
  // 没有本机覆盖文件时忽略
}

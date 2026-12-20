/**
 * jdy2-audit: Z-109 默认 axios 实例的 401 兜底（由 overlay/patches.d/70-frontend.mjs 接进 store/modules/auth/index.ts）。
 *
 * 背景：上游有 30 多个接口文件直接用裸的 `axios.get/post`，这些请求收到 401 没有任何处理；
 * 以前靠「每次切路由都查一次 /auth/me」顺带发现掉线。那个做法让后端压力跟点击次数成正比，已经改成 5 分钟查一次，
 * 所以「发现掉线」要挪到请求层：网关接口回 401（或明确的未登录提示）时，统一清会话、回登录页。
 *
 * 只管发往本平台网关 /api/v1/ 的请求：
 *   - axios.create() 出来的实例（消息中心 crontab、数据工厂等）不继承默认实例的拦截器，本来就各管各的；
 *   - 发往别的服务的裸请求即使回 401，也不代表平台会话失效，不能因此把人登出。
 * 登录 / 注册这类公开接口的 401 是业务错误（密码不对），上游的 isSessionExpiredHttpError 已经排除。
 *
 * 顺带认网关新增的两个返回（A 包）：
 *   - 403 MUST_CHANGE_PASSWORD：账号被要求先改密码，除认证接口外全部被网关拒绝。这里刷新一次身份并把人带到改密页，
 *     否则用户只会看到一串「无权限」的报错，不知道该做什么。
 *   - 503 AUTH_SERVICE_UNAVAILABLE：登录校验服务暂时不可用，是「稍后重试」，不是掉线 —— 不登出
 *     （isSessionExpiredHttpError 只认 401 和明确的未登录提示，503 本来就不会命中，这里写明免得以后有人改错）。
 * 其余几个新返回码（PUBLIC_SMS_FLOW_CLOSED、TOO_MANY_ATTEMPTS、AI_STREAM_LIMIT）网关都带了中文 message，
 * 各页面现有的「显示 response.data.message」已经能把它们显示出来，不需要额外处理。
 */
import axios from 'axios';
import { router } from '@/router';
import { useAuthStore } from '@/store/modules/auth';
import { getServiceBaseURL } from '@/utils/service';
import { handleHttpUnauthorized, isSessionExpiredHttpError } from './shared';

let installed = false;

function isGatewayApiRequest(error: unknown): boolean {
  if (!axios.isAxiosError(error)) return false;
  const raw = error.config?.url || '';
  if (!raw) return false;
  try {
    const origin = window.location.origin;
    const base = error.config?.baseURL || origin;
    const target = new URL(raw, new URL(base, origin));
    const gateway = new URL(getServiceBaseURL() || origin, origin);
    return target.origin === gateway.origin && target.pathname.startsWith('/api/v1/');
  } catch {
    return false;
  }
}

let redirectingToChangePassword = false;

function isMustChangePassword(error: unknown): boolean {
  if (!axios.isAxiosError(error) || error.response?.status !== 403) return false;
  const data = error.response.data as { code?: unknown } | null | undefined;
  return Boolean(data && typeof data === 'object' && data.code === 'MUST_CHANGE_PASSWORD');
}

async function goChangePassword(): Promise<void> {
  if (redirectingToChangePassword) return;
  if (router.currentRoute.value.name === 'user-center_change-password') return;
  redirectingToChangePassword = true;
  try {
    // 重新取一次 /auth/me，让 userInfo.mustChangePassword 变成 true：路由守卫据此把所有页面都导向改密页
    await useAuthStore().getUserInfo();
    await router.replace({ name: 'user-center_change-password', query: { forced: '1' } });
  } catch {
    // 跳转失败不影响原请求的报错
  } finally {
    redirectingToChangePassword = false;
  }
}

export function installJdy2Axios401Guard(): void {
  if (installed) return;
  installed = true;
  axios.interceptors.response.use(
    (response) => response,
    (error) => {
      if (isGatewayApiRequest(error) && isSessionExpiredHttpError(error)) {
        // handleHttpUnauthorized 自带防重入；这里不等它，原请求照常以失败返回给调用方
        handleHttpUnauthorized(error).catch(() => undefined);
      } else if (isGatewayApiRequest(error) && isMustChangePassword(error)) {
        goChangePassword().catch(() => undefined);
      }
      return Promise.reject(error);
    },
  );
}

import axios, { type AxiosError } from 'axios';
import { router } from '@/router';
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';
import { $t } from '@/locales';
import { fetchRefreshToken } from '../api';
import type { RequestInstanceState } from './type';
import { handleSupportUnauthorized } from '@/components/support-view/support-runtime'; // jdy2-admin: Y3 shared import
import { handleDelegateUnauthorized } from '@/components/delegation/delegate-runtime'; // jdy2-partner-F: shared import

/** 未登录态可调用的认证接口（业务 401 不应触发全局登出） */
const PUBLIC_AUTH_API_PATHS = [
  '/api/v1/auth/login',
  '/api/v1/auth/register',
  '/api/v1/auth/companies',
  '/api/v1/auth/sms/send',
  '/api/v1/auth/reset-password',
  '/api/v1/auth/prelogin-session',
  '/api/v1/auth/create-enterprise',
] as const;

let handlingUnauthorized = false;
let unauthorizedMsgShown = false;

function requestCarriedAuthorization(error: AxiosError): boolean {
  const headers = error.config?.headers;
  if (!headers) return false;
  const auth = headers.Authorization ?? headers.authorization;
  return Boolean(auth);
}

function resolveRequestUrl(error: AxiosError): string {
  const raw = error.config?.url || '';
  if (raw.startsWith('http')) return raw;
  const base = error.config?.baseURL || '';
  if (base) return `${base.replace(/\/$/, '')}/${raw.replace(/^\//, '')}`;
  return raw;
}

function isPublicAuthApi(url: string): boolean {
  return PUBLIC_AUTH_API_PATHS.some((path) => url.includes(path));
}

function readBackendMessage(error: AxiosError): string | undefined {
  const data = error.response?.data as { message?: string } | undefined;
  return data?.message;
}

function isUnauthenticatedBackendMessage(message: string | undefined): boolean {
  if (!message) return false;
  const normalized = message.trim();
  return (
    normalized === '未登录' ||
    normalized === 'Unauthenticated' ||
    normalized === 'Unauthenticated.' ||
    normalized === 'Missing or invalid Authorization header'
  );
}

/** Whether this error means the session is gone (401 / Unauthenticated / 未登录). */
export function isSessionExpiredHttpError(error: unknown): boolean {
  if (!axios.isAxiosError(error)) {
    return error instanceof Error && isUnauthenticatedBackendMessage(error.message);
  }

  const status = error.response?.status;
  const message = readBackendMessage(error);
  const isUnauthorizedStatus = status === 401;
  const isUnauthenticatedMessage = isUnauthenticatedBackendMessage(message);

  if (!isUnauthorizedStatus && !isUnauthenticatedMessage) return false;

  const url = resolveRequestUrl(error);
  const carriedAuth = requestCarriedAuthorization(error);

  // Public login/register 401 is a business error, not a session drop.
  // /auth/me and other APIs: 401 / 未登录 means session expired, even without Authorization.
  if (isPublicAuthApi(url) && !carriedAuth) {
    return false;
  }

  return true;
}

function shouldShowUnauthorizedMessage(): boolean {
  const path = router.currentRoute.value.path;
  return !path.includes('/login');
}

/**
 * Token 失效时清会话并跳转登录（防重入；登录页上的公开认证接口不触发）。
 */
export async function handleHttpUnauthorized(error?: unknown): Promise<void> {
  if (error !== undefined && !isSessionExpiredHttpError(error)) return;
  // jdy2-partner-F: delegate 401 —— 委托 token 到期 / 被收回：只清本标签页 sessionStorage，落到「委托已结束」页；伙伴本人登录态不动
  // jdy2-admin: Y3 support 401 —— 只读会话到期 / 被撤销 / 已结束：只清本标签页，落到「代查看已结束」页；员工本人登录态不动
  if (handleSupportUnauthorized()) return;
  if (handleDelegateUnauthorized()) return;
  if (handlingUnauthorized) return;

  handlingUnauthorized = true;
  try {
    const authStore = useAuthStore();

    if (shouldShowUnauthorizedMessage() && !unauthorizedMsgShown) {
      unauthorizedMsgShown = true;
      window.$message?.warning($t('request.logoutMsg'));
      setTimeout(() => {
        unauthorizedMsgShown = false;
      }, 3000);
    }

    await authStore.resetStore();
  } finally {
    handlingUnauthorized = false;
  }
}

export function getAuthorization() {
  const token = localStg.get('token');
  const Authorization = token ? `Bearer ${token}` : null;

  return Authorization;
}

/** refresh token */
async function handleRefreshToken() {
  const { resetStore } = useAuthStore();

  const rToken = localStg.get('refreshToken') || '';
  const { error, data } = await fetchRefreshToken(rToken);
  if (!error) {
    localStg.set('token', data.token);
    localStg.set('refreshToken', data.refreshToken);
    return true;
  }

  resetStore();

  return false;
}

export async function handleExpiredRequest(state: RequestInstanceState) {
  if (!state.refreshTokenFn) {
    state.refreshTokenFn = handleRefreshToken();
  }

  const success = await state.refreshTokenFn;

  setTimeout(() => {
    state.refreshTokenFn = null;
  }, 1000);

  return success;
}

export function showErrorMsg(state: RequestInstanceState, message: string) {
  if (!state.errMsgStack?.length) {
    state.errMsgStack = [];
  }

  const isExist = state.errMsgStack.includes(message);

  if (!isExist) {
    state.errMsgStack.push(message);

    window.$message?.error({
      message,
      onClose: () => {
        state.errMsgStack = state.errMsgStack.filter((msg) => msg !== message);

        setTimeout(() => {
          state.errMsgStack = [];
        }, 5000);
      },
    });
  }
}

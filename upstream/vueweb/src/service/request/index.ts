import { ElMessage } from 'element-plus';
import type { AxiosResponse } from 'axios';
import { BACKEND_ERROR_CODE, createFlatRequest } from '@sa/axios';
import { router } from '@/router';
import { isSubscriptionExpiredPayload } from '@/service/api/company-subscription';
import { useAuthStore } from '@/store/modules/auth';
import { useSubscriptionStore } from '@/store/modules/subscription';
import { getServiceBaseURL } from '@/utils/service';
import { $t } from '@/locales';
import {
  getAuthorization,
  handleExpiredRequest,
  handleHttpUnauthorized,
  isSessionExpiredHttpError,
  showErrorMsg,
} from './shared';
import type { RequestInstanceState } from './type';
import { handleBillingError, installBillingAxiosGuard } from '@/components/billing/billing-guard'; // jdy2-billing: E request import

// 上游 30 多个接口文件直接用裸 axios，它们收到 402 / 403 / 409 / 503 的计费码也要弹同一个对话框（只弹框，错误照常抛给调用方）
installBillingAxiosGuard();

const baseURL = getServiceBaseURL();

function getHttpStatusFromError(error: unknown) {
  const err = error as {
    response?: { status?: number; data?: unknown };
    status?: number;
    code?: string | number;
    config?: { url?: string };
  };

  const status = err?.response?.status ?? err?.status;
  if (typeof status === 'number') return status;

  const codeNum = Number(err?.code);
  if (Number.isFinite(codeNum)) return codeNum;

  return null;
}

function isExceptionRoute() {
  const currentPath = router.currentRoute.value.path;
  return currentPath.includes('/exception');
}

function isSubscriptionExpiredError(error: unknown) {
  const err = error as { response?: { status?: number; data?: unknown }; code?: string };
  if (err?.code === 'SUBSCRIPTION_EXPIRED') return true;
  if (err?.response?.status === 403 && isSubscriptionExpiredPayload(err.response.data)) {
    return true;
  }
  return false;
}

function handleSubscriptionExpiredNotice(error: unknown) {
  try {
    const subscriptionStore = useSubscriptionStore();
    const payload = (error as { response?: { data?: { message?: string } } }).response?.data;
    ElMessage.warning(
      payload?.message ||
        '\u4F01\u4E1A\u5957\u9910\u5DF2\u5230\u671F\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F',
    );
    subscriptionStore.openExpiredDialog();
  } catch {
    // Pinia may not be ready
  }
}

function shouldSkipReadonlyGuardUrl(url: string) {
  return (
    url.includes('/companies/me/subscription') ||
    url.includes('/api/v1/auth/') ||
    url.includes('/auth/') ||
    url.includes('/api/v1/platform/') ||
    url.includes('/platform/')
  );
}

function assertWritableWhenSubscriptionActive(config: {
  method?: string;
  url?: string;
  headers?: unknown;
}) {
  const method = String(config.method || 'get').toLowerCase();
  const url = String(config.url || '');
  if (!['post', 'put', 'patch', 'delete'].includes(method) || shouldSkipReadonlyGuardUrl(url)) {
    return;
  }

  try {
    const subscriptionStore = useSubscriptionStore();
    if (!subscriptionStore.readonly) return;

    const message =
      subscriptionStore.status === 'frozen'
        ? '\u4F01\u4E1A\u5957\u9910\u5DF2\u51BB\u7ED3\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F'
        : '\u4F01\u4E1A\u5957\u9910\u5DF2\u5230\u671F\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F';
    ElMessage.warning(message);
    subscriptionStore.openExpiredDialog();
    throw Object.assign(new Error(message), {
      code: 'SUBSCRIPTION_EXPIRED',
      config,
    });
  } catch (error) {
    if ((error as { code?: string })?.code === 'SUBSCRIPTION_EXPIRED') {
      throw error;
    }
    // Pinia not ready — continue
  }
}

function shouldSkipExceptionRedirect(error: unknown) {
  const err = error as { config?: { url?: string } };
  const url = err?.config?.url || '';
  if (url.includes('/login')) return true;
  if (isExceptionRoute()) return true;
  if (isSubscriptionExpiredError(error)) return true;
  return false;
}

function redirectToExceptionByStatus(status: number | null) {
  if (isExceptionRoute()) return;
  if (status === 403) {
    router.replace('/exception/403').catch(() => {});
    return;
  }
  if (status === 404) {
    router.replace('/exception/404').catch(() => {});
    return;
  }
  router.replace('/exception/500').catch(() => {});
}

const apifoxToken = import.meta.env.VITE_APIFOX_TOKEN?.trim();

export const request = createFlatRequest(
  {
    baseURL,
    headers: apifoxToken ? { apifoxToken } : undefined,
  },
  {
    defaultState: {
      errMsgStack: [],
      refreshTokenPromise: null,
    } as RequestInstanceState,
    transform(response: AxiosResponse<App.Service.Response<any>>) {
      return response.data.data;
    },
    async onRequest(config) {
      const Authorization = getAuthorization();
      Object.assign(config.headers, { Authorization });
      assertWritableWhenSubscriptionActive(config);
      return config;
    },
    isBackendSuccess(response) {
      // when the backend response code is "0000"(default), it means the request is success
      // to change this logic by yourself, you can modify the `VITE_SERVICE_SUCCESS_CODE` in `.env` file
      return String(response.data.code) === import.meta.env.VITE_SERVICE_SUCCESS_CODE;
    },
    async onBackendFail(response, instance) {
      const authStore = useAuthStore();
      const responseCode = String(response.data.code);

      function handleLogout() {
        authStore.resetStore();
      }

      function logoutAndCleanup() {
        handleLogout();
        window.removeEventListener('beforeunload', handleLogout);

        request.state.errMsgStack = request.state.errMsgStack.filter(
          (msg) => msg !== response.data.msg,
        );
      }

      // when the backend response code is in `logoutCodes`, it means the user will be logged out and redirected to login page
      const logoutCodes = import.meta.env.VITE_SERVICE_LOGOUT_CODES?.split(',') || [];
      if (logoutCodes.includes(responseCode)) {
        handleLogout();
        return null;
      }

      // when the backend response code is in `modalLogoutCodes`, it means the user will be logged out by displaying a modal
      const modalLogoutCodes = import.meta.env.VITE_SERVICE_MODAL_LOGOUT_CODES?.split(',') || [];
      if (
        modalLogoutCodes.includes(responseCode) &&
        !request.state.errMsgStack?.includes(response.data.msg)
      ) {
        request.state.errMsgStack = [...(request.state.errMsgStack || []), response.data.msg];

        // prevent the user from refreshing the page
        window.addEventListener('beforeunload', handleLogout);

        window.$messageBox
          ?.confirm(response.data.msg, $t('common.error'), {
            confirmButtonText: $t('common.confirm'),
            cancelButtonText: $t('common.cancel'),
            type: 'error',
            closeOnClickModal: false,
            closeOnPressEscape: false,
          })
          .then(() => {
            logoutAndCleanup();
          });

        return null;
      }

      // when the backend response code is in `expiredTokenCodes`, it means the token is expired, and refresh token
      // the api `refreshToken` can not return error code in `expiredTokenCodes`, otherwise it will be a dead loop, should return `logoutCodes` or `modalLogoutCodes`
      const expiredTokenCodes = import.meta.env.VITE_SERVICE_EXPIRED_TOKEN_CODES?.split(',') || [];
      if (expiredTokenCodes.includes(responseCode)) {
        const success = await handleExpiredRequest(request.state);
        if (success) {
          const Authorization = getAuthorization();
          Object.assign(response.config.headers, { Authorization });

          return instance.request(response.config) as Promise<AxiosResponse>;
        }
      }

      return null;
    },
    onError(error) {
      // jdy2-billing: E request onError —— 计费码（额度不足 / 余额不足 / 功能未开通 / 并发上限 / 计费不可用）弹统一对话框，
      // 不再按 HTTP 状态跳 /exception/403、500，也不再 toast（对话框里已经说清楚了）
      if (handleBillingError(error)) return;
      let message = error.message;
      let backendErrorCode = '';

      if (error.code === BACKEND_ERROR_CODE) {
        message = error.response?.data?.msg || message;
        backendErrorCode = String(error.response?.data?.code || '');
      }

      const modalLogoutCodes = import.meta.env.VITE_SERVICE_MODAL_LOGOUT_CODES?.split(',') || [];
      if (modalLogoutCodes.includes(backendErrorCode)) {
        return;
      }

      const expiredTokenCodes = import.meta.env.VITE_SERVICE_EXPIRED_TOKEN_CODES?.split(',') || [];
      if (expiredTokenCodes.includes(backendErrorCode)) {
        return;
      }

      const status = getHttpStatusFromError(error);
      if (status === 401 || isSessionExpiredHttpError(error)) {
        handleHttpUnauthorized(error).catch(() => undefined);
        return;
      }

      if (isSubscriptionExpiredError(error)) {
        handleSubscriptionExpiredNotice(error);
        return;
      }

      if (!shouldSkipExceptionRedirect(error)) {
        redirectToExceptionByStatus(status);
      }

      showErrorMsg(request.state, message);
    },
  },
);

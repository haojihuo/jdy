import { ElMessage } from 'element-plus';
import axios, { type AxiosError, type InternalAxiosRequestConfig } from 'axios';
import { isSubscriptionExpiredPayload } from '@/service/api/company-subscription';
import { useSubscriptionStore } from '@/store/modules/subscription';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization, handleHttpUnauthorized } from './shared';

/**
 * 带 Bearer 的裸 axios 实例（auth、menu 等不走 createFlatRequest 的接口）。
 * 响应 401 或 Unauthenticated 时统一走 handleHttpUnauthorized。
 */
export const authorizedHttp = axios.create({
  baseURL: getServiceBaseURL(),
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

const WRITE_METHODS = new Set(['post', 'put', 'patch', 'delete']);

function isWriteMethod(method?: string) {
  return WRITE_METHODS.has(String(method || 'get').toLowerCase());
}

function shouldSkipReadonlyGuard(url?: string) {
  if (!url) return false;
  if (url.includes('/companies/me/subscription')) return true;
  if (url.includes('/api/v1/auth/') || url.includes('/auth/')) return true;
  if (url.includes('/api/v1/platform/') || url.includes('/platform/')) return true;
  return false;
}

authorizedHttp.interceptors.request.use((config: InternalAxiosRequestConfig) => {
  const Authorization = getAuthorization();
  if (Authorization) {
    config.headers.Authorization = Authorization;
  }

  // Frontend pre-block for known readonly tenants (reduces noise; backend still enforces).
  if (isWriteMethod(config.method) && !shouldSkipReadonlyGuard(config.url)) {
    try {
      const subscriptionStore = useSubscriptionStore();
      if (subscriptionStore.readonly) {
        const message =
          subscriptionStore.status === 'frozen'
            ? '\u4F01\u4E1A\u5957\u9910\u5DF2\u51BB\u7ED3\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F'
            : '\u4F01\u4E1A\u5957\u9910\u5DF2\u5230\u671F\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F';
        ElMessage.warning(message);
        subscriptionStore.openExpiredDialog();
        return Promise.reject(
          Object.assign(new Error(message), {
            code: 'SUBSCRIPTION_EXPIRED',
            config,
            isSubscriptionReadonly: true,
          }),
        );
      }
    } catch {
      // Pinia may not be ready during early boot; let the request proceed.
    }
  }

  return config;
});

authorizedHttp.interceptors.response.use(
  (response) => response,
  async (error: AxiosError) => {
    if ((error as { isSubscriptionReadonly?: boolean }).isSubscriptionReadonly) {
      return Promise.reject(error);
    }

    const status = error.response?.status;
    const payload = error.response?.data;
    if (status === 403 && isSubscriptionExpiredPayload(payload)) {
      try {
        const subscriptionStore = useSubscriptionStore();
        const message =
          (payload as { message?: string })?.message ||
          '\u4F01\u4E1A\u5957\u9910\u5DF2\u5230\u671F\uFF0C\u5F53\u524D\u4E3A\u53EA\u8BFB\u6A21\u5F0F';
        ElMessage.warning(message);
        subscriptionStore.openExpiredDialog();
      } catch {
        // ignore
      }
      return Promise.reject(error);
    }

    await handleHttpUnauthorized(error);
    return Promise.reject(error);
  },
);

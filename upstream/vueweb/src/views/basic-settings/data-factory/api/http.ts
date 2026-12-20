import axios from 'axios';
import { getAuthorization, handleHttpUnauthorized } from '@/service/request/shared';
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';

const baseURL = import.meta.env.VITE_API_BASE_URL ?? '';

const DF_GATEWAY_PREFIX =
  (import.meta.env.VITE_DF_API_PREFIX as string | undefined)?.replace(/\/$/, '') ?? '';

export const http = axios.create({
  baseURL,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

function resolveCompanyId(): string | undefined {
  const authStore = useAuthStore();
  const fromStore = authStore.userInfo.companyId;
  if (fromStore !== undefined && fromStore !== null && fromStore > 0) {
    return String(fromStore);
  }

  const fromStorage = localStg.get('companyId');
  if (fromStorage !== undefined && fromStorage !== null && String(fromStorage) !== '') {
    return String(fromStorage);
  }

  const envCid = import.meta.env.VITE_FORMS_COMPANY_ID ?? import.meta.env.VITE_COMPANY_ID;
  if (envCid !== undefined && envCid !== '') return String(envCid);

  return import.meta.env.DEV ? '1' : undefined;
}

function resolveOperatorId(): string | undefined {
  const authStore = useAuthStore();
  const uid = authStore.userInfo.userId;
  if (uid) return uid;

  const last = localStg.get('lastLoginUserId');
  return last || undefined;
}

function rewriteDataFactoryUrl(url: string | undefined): string | undefined {
  if (!url || !DF_GATEWAY_PREFIX || DF_GATEWAY_PREFIX === '/api/v1') return url;
  if (url.startsWith('/api/v1/data-factory')) return url;
  if (url.startsWith('/api/v1/oss/')) return url;
  if (url.startsWith('/api/v1/')) {
    return DF_GATEWAY_PREFIX + url.slice('/api/v1'.length);
  }
  return url;
}

http.interceptors.request.use((config) => {
  const auth = getAuthorization();
  if (auth) {
    config.headers.Authorization = auth;
  }

  const cid = resolveCompanyId();
  if (cid) {
    config.headers['X-Company-Id'] = cid;
  }

  const operatorId = resolveOperatorId();
  if (operatorId) {
    config.headers['X-Operator-Id'] = operatorId;
  }

  if (config.data instanceof FormData) {
    delete config.headers['Content-Type'];
  }

  if (config.url) {
    config.url = rewriteDataFactoryUrl(config.url);
  }

  return config;
});

http.interceptors.response.use(
  (response) => response,
  async (error) => {
    await handleHttpUnauthorized(error);
    return Promise.reject(error);
  },
);

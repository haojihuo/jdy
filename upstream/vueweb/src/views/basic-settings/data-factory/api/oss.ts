import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { CHUNK_THRESHOLD, uploadFileInChunks } from '@/service/api/oss-chunk'; // jdy2-chunk: import
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';

const baseURL = import.meta.env.VITE_API_BASE_URL ?? '';

/** OSS 上传专用客户端：不走 data-factory URL 重写 */
export const ossHttp = axios.create({
  baseURL,
  headers: {
    Accept: 'application/json',
  },
});

export interface OssFileRecord {
  id: number;
  enterprise_id?: number;
  biz_domain?: string | null;
  object_key?: string;
  origin_filename?: string;
  mime_type?: string;
  size?: number;
  status?: string;
}

function resolveCompanyId(): number {
  const authStore = useAuthStore();
  const fromStore = authStore.userInfo.companyId;
  if (fromStore !== undefined && fromStore !== null && fromStore > 0) {
    return fromStore;
  }

  const fromStorage = localStg.get('companyId');
  if (fromStorage !== undefined && fromStorage !== null && String(fromStorage) !== '') {
    const parsed = Number(fromStorage);
    if (Number.isInteger(parsed) && parsed > 0) return parsed;
  }

  const envCid = import.meta.env.VITE_FORMS_COMPANY_ID ?? import.meta.env.VITE_COMPANY_ID;
  if (envCid !== undefined && envCid !== '') {
    const parsed = Number(envCid);
    if (Number.isInteger(parsed) && parsed > 0) return parsed;
  }

  return import.meta.env.DEV ? 1 : 1;
}

function resolveOperatorId(): string | undefined {
  const authStore = useAuthStore();
  const uid = authStore.userInfo.userId;
  if (uid) return uid;

  const last = localStg.get('lastLoginUserId');
  return last || undefined;
}

ossHttp.interceptors.request.use((config) => {
  const auth = getAuthorization();
  if (auth) {
    config.headers.Authorization = auth;
  }

  const cid = resolveCompanyId();
  config.headers['X-Company-Id'] = String(cid);

  const operatorId = resolveOperatorId();
  if (operatorId) {
    config.headers['X-Operator-Id'] = operatorId;
  }

  if (config.data instanceof FormData) {
    delete config.headers['Content-Type'];
  }

  return config;
});

/** OSS 单文件上传（经 backend /api/v1/oss/files 网关） */
export async function uploadOssFile(file: File): Promise<OssFileRecord> {
  // jdy2-chunk: large file
  if (file.size > CHUNK_THRESHOLD) {
    const record = await uploadFileInChunks<OssFileRecord>(file, {
      baseUrl: baseURL,
      headers: () => {
        const auth = getAuthorization();
        return { Accept: 'application/json', ...(auth ? { Authorization: auth } : {}) };
      },
      bizDomain: 'data-factory',
    });
    if (!record?.id) throw new Error('OSS 上传成功但未返回文件 ID');
    return record;
  }
  const form = new FormData();
  form.append('enterprise_id', String(resolveCompanyId()));
  form.append('biz_domain', 'data-factory');
  form.append('file', file);

  const operatorId = resolveOperatorId();
  if (operatorId) {
    form.append('operator_id', operatorId);
  }

  const { data } = await ossHttp.post<OssFileRecord>('/api/v1/oss/files', form);
  if (!data?.id) {
    throw new Error('OSS 上传成功但未返回文件 ID');
  }

  return data;
}

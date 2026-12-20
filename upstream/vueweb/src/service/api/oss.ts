import axios from 'axios';
import { useAuthStore } from '@/store/modules/auth';
import { localStg } from '@/utils/storage';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { CHUNK_THRESHOLD, uploadFileInChunks } from './oss-chunk'; // jdy2-chunk: import

const SYSTEM_APP_ICON_BIZ_DOMAIN = 'system-app';

export interface OssFileRecord {
  id: number;
  enterprise_id?: number;
  biz_domain?: string | null;
  origin_filename?: string;
  mime_type?: string;
  size?: number;
  status?: string;
  access_url?: string;
}

export interface OssFileDetail extends OssFileRecord {
  access_url: string;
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

  return 1;
}

function resolveOperatorId(): string | undefined {
  const authStore = useAuthStore();
  const uid = authStore.userInfo.userId;
  if (uid) return uid;

  const last = localStg.get('lastLoginUserId');
  return last || undefined;
}

function ossAuthHeaders(): Record<string, string> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  headers['X-Company-Id'] = String(resolveCompanyId());
  const operatorId = resolveOperatorId();
  if (operatorId) headers['X-Operator-Id'] = operatorId;
  return headers;
}

/** POST /api/v1/oss/files — 单文件上传（经 backend 网关） */
export async function uploadOssFile(
  file: File,
  bizDomain: string,
  options?: {
    visibility?: 'private' | 'public';
    bizId?: string;
    /** 上传进度 0-100；浏览器拿不到总大小时不回调 */
    onProgress?: (percent: number) => void;
  },
): Promise<OssFileRecord> {
  // jdy2-chunk: large file
  if (file.size > CHUNK_THRESHOLD) {
    const record = await uploadFileInChunks<OssFileRecord>(file, {
      baseUrl: getServiceBaseURL(),
      headers: ossAuthHeaders,
      bizDomain,
      ...options,
    });
    if (!record?.id) throw new Error('OSS 上传成功但未返回文件 ID');
    return record;
  }
  const form = new FormData();
  form.append('enterprise_id', String(resolveCompanyId()));
  form.append('biz_domain', bizDomain);
  form.append('file', file);
  if (options?.visibility) {
    form.append('visibility', options.visibility);
  }
  if (options?.bizId) {
    form.append('biz_id', options.bizId);
  }
  const operatorId = resolveOperatorId();
  if (operatorId) {
    form.append('operator_id', operatorId);
  }

  const { data } = await axios.post<OssFileRecord>(
    `${getServiceBaseURL()}/api/v1/oss/files`,
    form,
    {
      headers: ossAuthHeaders(),
      onUploadProgress: options?.onProgress
        ? (event) => {
            if (!event.total) return;
            options.onProgress?.(Math.min(100, Math.round((event.loaded / event.total) * 100)));
          }
        : undefined,
    },
  );

  if (!data?.id) {
    throw new Error('OSS 上传成功但未返回文件 ID');
  }

  return data;
}

/** GET /api/v1/oss/files/{id} — 取可访问 URL（写入 system_apps.icon） */
export async function fetchOssFileAccessUrl(fileId: number): Promise<string> {
  const { data } = await axios.get<OssFileDetail>(
    `${getServiceBaseURL()}/api/v1/oss/files/${fileId}`,
    { headers: ossAuthHeaders() },
  );
  const url = data?.access_url?.trim();
  if (!url) {
    throw new Error('OSS 文件详情未返回 access_url');
  }
  return url;
}

const CONTRACT_RAW_EXT_BY_MIME: Record<string, string> = {
  'image/png': 'png',
  'image/jpeg': 'jpg',
  'image/jpg': 'jpg',
  'image/webp': 'webp',
  'image/gif': 'gif',
  'image/bmp': 'bmp',
  'application/pdf': 'pdf',
};

/**
 * 合同附件和付款凭证走登录后的文件流，返回带文件名的 blob 地址。
 * 地址不能在退出登录后继续打开。
 */
export async function fetchOssContractObjectUrl(fileId: number): Promise<string> {
  const response = await axios.get<Blob>(`${getServiceBaseURL()}/api/v1/oss/files/${fileId}/raw`, {
    headers: ossAuthHeaders(),
    responseType: 'blob',
  });
  const blob = response.data;
  if (!(blob instanceof Blob) || blob.size === 0 || blob.type.includes('json')) {
    throw new Error('合同附件读取失败');
  }
  const ext = CONTRACT_RAW_EXT_BY_MIME[blob.type] ?? '';
  const name = ext ? `attachment.${ext}` : 'attachment';
  return `${URL.createObjectURL(blob)}#${encodeURIComponent(name)}`;
}

/** 审批签名走登录后的文件流，不使用永久静态地址。 */
export async function fetchOssSignatureObjectUrl(fileId: number): Promise<string> {
  const response = await axios.get<Blob>(`${getServiceBaseURL()}/api/v1/oss/files/${fileId}/raw`, {
    headers: ossAuthHeaders(),
    responseType: 'blob',
  });
  const blob = response.data;
  if (!(blob instanceof Blob) || blob.size === 0 || blob.type.includes('json')) {
    throw new Error('签名读取失败');
  }
  return URL.createObjectURL(blob);
}

/** 从 OSS access_url 提取相对路径（入库只存 /storage/...，域名由 company-service OSS_PUBLIC_URL 拼接） */
export function ossAccessUrlToStoragePath(accessUrl: string): string {
  const trimmed = accessUrl.trim();
  if (trimmed.startsWith('/storage/')) {
    return trimmed;
  }
  try {
    const pathname = new URL(trimmed).pathname;
    if (pathname.startsWith('/storage/')) {
      return pathname;
    }
  } catch {
    // fall through
  }
  throw new Error('OSS 返回的地址无效，无法提取 /storage/ 路径');
}

/** 系统应用图标：上传图片并返回相对路径（≤512 字符，供 system_apps.icon 入库） */
export async function uploadSystemAppIconUrl(file: File): Promise<string> {
  const record = await uploadOssFile(file, SYSTEM_APP_ICON_BIZ_DOMAIN, { visibility: 'public' });
  const accessUrl = await fetchOssFileAccessUrl(record.id);
  const path = ossAccessUrlToStoragePath(accessUrl);
  if (path.length > 512) {
    throw new Error('图标路径过长，请联系管理员检查 OSS 配置');
  }
  return path;
}

/** 拒绝将 base64 数据 URL 写入 system_apps.icon */
export function assertIconIsNotDataUrl(icon: string | undefined | null): void {
  if (icon && icon.trim().toLowerCase().startsWith('data:')) {
    throw new Error('图标须先上传至 OSS，不能直接提交 Base64 数据');
  }
}

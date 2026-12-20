import axios from 'axios';
import {
  type CrontabResponse,
  crontabAxios,
  getCrontabBaseURL,
  unwrapCrontabPayload,
} from './crontab';

const ALLOWED_IMAGE_TYPES = new Set(['image/jpeg', 'image/png']);

export function validateMessageUploadFile(file: File): { valid: boolean; message?: string } {
  if (!ALLOWED_IMAGE_TYPES.has(file.type)) {
    return { valid: false, message: '请上传 JPG 或 PNG 图片' };
  }
  return { valid: true };
}

function formatFileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function resolveUploadErrorMessage(err: unknown, file?: File): string {
  if (!axios.isAxiosError(err)) return '图片上传失败，请检查网络后重试';

  const status = err.response?.status;
  const body = err.response?.data;
  let serverMessage = '';
  if (typeof body === 'string') {
    serverMessage = body.trim();
  } else if (body && typeof body === 'object') {
    serverMessage = String(
      (body as { message?: string; msg?: string }).message || (body as { msg?: string }).msg || '',
    ).trim();
  }

  if (status === 413) {
    const sizeHint = file ? `（当前约 ${formatFileSize(file.size)}）` : '';
    return serverMessage || `图片超过服务器大小限制${sizeHint}，请压缩后重试`;
  }
  if (status === 401 || status === 403) return '图片上传权限异常，请重新登录';
  if (err.code === 'ECONNABORTED') return '图片上传超时，请重试';
  if (status && status >= 500) {
    return serverMessage || '图片上传服务异常，请稍后重试';
  }
  if (serverMessage) return serverMessage;

  if (!status) {
    return '上传失败：网络异常或被网关拒绝，请检查登录状态后重试';
  }

  return '图片上传失败，请稍后重试';
}

/**
 * 消息服务文件上传
 *
 * 上传图片或附件，保存至 upload/{Ymd}/ 目录。
 * 成功返回文件相对路径，如 ../upload/20260805/153045banner.png
 */
export async function uploadMessageFile(
  file: File,
  signal?: AbortSignal,
): Promise<CrontabResponse<string>> {
  const validation = validateMessageUploadFile(file);
  if (!validation.valid) {
    return { data: null, error: new Error(validation.message || '图片不符合上传要求') };
  }

  const formData = new FormData();
  formData.append('file', file);

  try {
    const response = await crontabAxios({
      url: `${getCrontabBaseURL()}/Api.uploadfile`,
      method: 'post',
      data: formData,
      signal,
    });
    return unwrapCrontabPayload<string>(response.data);
  } catch (err) {
    // eslint-disable-next-line no-console -- 上传失败时保留服务端错误供排查
    console.error('[message-service] uploadMessageFile failed:', err);
    return { data: null, error: new Error(resolveUploadErrorMessage(err, file)) };
  }
}

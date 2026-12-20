/**
 * 新建推广模板：底片的前端预检与上传失败提示（F3 修复 V1/V2 P2）。纯函数，便于单测。
 * 上限来自接口（partner-service promo.upload_mb = jdy2.conf JDY2_PROMO_UPLOAD_MB，默认 20MB）；超过上限时 nginx 直接 413 断连接，
 * 浏览器只看到 net::ERR_FAILED，原来页面只提示「网络连接异常」。
 */
export const PROMO_VIDEO_EXT = ['mp4', 'mov', 'webm'];
export const DEFAULT_UPLOAD_MB = 20;

export function extOf(name: string): string {
  const i = name.lastIndexOf('.');
  return i >= 0 ? name.slice(i + 1).toLowerCase() : '';
}

/** 选中文件后立即检查：格式、大小。返回空串 = 可以上传 */
export function videoPickError(file: { name: string; size: number } | null | undefined, maxMb: number = DEFAULT_UPLOAD_MB): string {
  if (!file) return '';
  const ext = extOf(file.name);
  if (!PROMO_VIDEO_EXT.includes(ext)) {
    return `底片只支持 MP4 / MOV / WebM${ext ? `，「.${ext}」格式请先转成 MP4 再上传` : ''}`;
  }
  if (file.size > maxMb * 1024 * 1024) {
    return `底片 ${(file.size / 1048576).toFixed(1)}MB，超过 ${maxMb}MB 上限：请压缩后再传，或改选「https 地址」`;
  }
  return '';
}

/** 上传请求失败的提示：413 / 连接被断（大文件被 nginx 拒收）→ 说清楚是太大；其他返回空串交给通用错误处理 */
export function uploadFailText(e: unknown, fileSize: number, maxMb: number = DEFAULT_UPLOAD_MB): string {
  const err = e as { response?: { status?: number }; code?: string; message?: string; isAxiosError?: boolean } | null;
  const status = err?.response?.status;
  if (status === 413) return `底片超过服务器允许的上传大小（${maxMb}MB），请压缩后再传，或改选「https 地址」`;
  const noResponse = Boolean(err?.isAxiosError) && !err?.response;
  if (noResponse && fileSize > 0 && fileSize >= Math.min(maxMb, DEFAULT_UPLOAD_MB) * 1024 * 1024 * 0.9) {
    return `上传被服务器中断：底片 ${(fileSize / 1048576).toFixed(1)}MB 可能超过上传上限（${maxMb}MB），请压缩后再传，或改选「https 地址」`;
  }
  return '';
}

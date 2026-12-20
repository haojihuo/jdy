import { fetchOssSignatureObjectUrl } from '@/service/api/oss';

/** 详情页来回切换时同一张签名会反复出现，地址按文件 id 共用一份；失败的不缓存，下次重取 */
const urlCache = new Map<number, Promise<string>>();

export function signatureUrlOf(fileId: number): Promise<string> {
  let pending = urlCache.get(fileId);
  if (!pending) {
    pending = fetchOssSignatureObjectUrl(fileId);
    urlCache.set(fileId, pending);
    pending.catch(() => urlCache.delete(fileId));
  }
  return pending;
}

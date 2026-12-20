import axios from 'axios';
import { ElMessage } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';
import { needsAuthFetch, safeDirectSrc } from './auth-file-url';

export { needsAuthFetch, safeDirectSrc };

/**
 * 带登录凭证读取伙伴文件，返回 blob: 地址（F3 修复 E08 P1-2）。
 * 同一地址在本页生命周期里只取一次（Logo 在列表里会重复出现）；最多缓存 200 个，超出按先进先出回收。
 * 取不到（403 / 404 / 网络）返回 ''，调用方显示占位，不抛错。
 */
const cache = new Map<string, Promise<string>>();
const MAX = 200;

export function authFileUrl(url: string | null | undefined): Promise<string> {
  if (!needsAuthFetch(url)) return Promise.resolve(safeDirectSrc(url));
  const hit = cache.get(url);
  if (hit) return hit;
  const p = (async () => {
    try {
      const h: Record<string, string> = {};
      const a = getAuthorization();
      if (a) h.Authorization = a;
      const res = await axios.get(`${getServiceBaseURL()}${url}`, { headers: h, responseType: 'blob' });
      return URL.createObjectURL(res.data as Blob);
    } catch {
      cache.delete(url);
      return '';
    }
  })();
  cache.set(url, p);
  if (cache.size > MAX) {
    const oldest = cache.keys().next().value as string;
    const old = cache.get(oldest);
    cache.delete(oldest);
    old?.then((u) => u.startsWith('blob:') && URL.revokeObjectURL(u));
  }
  return p;
}

/** 点击打开（证书大图、附件、合同）：需要鉴权的先取 blob 再开新窗口，避免新窗口直连 401 */
export async function openAuthFile(url: string | null | undefined): Promise<boolean> {
  if (!url) return false;
  // 先同步开窗口，避免异步之后被浏览器当成弹窗拦截
  const win = window.open('', '_blank');
  const href = await authFileUrl(url);
  if (!href) {
    win?.close();
    ElMessage.warning('文件打不开：可能没有查看权限，或文件已被删除');
    return false;
  }
  if (win) {
    win.opener = null;
    win.location.href = href;
  } else {
    window.open(href, '_blank', 'noopener');
  }
  return true;
}

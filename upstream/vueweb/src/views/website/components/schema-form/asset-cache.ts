import { reactive } from 'vue';
import { type AssetDto, type LibraryItemDto, websiteApi } from '@/service/api/website';

/**
 * 企业官网 S3：素材缓存。配置里图片存 `asset:<id>`（S1-接口 §2.1），后台要显示缩略图就得把 id 换成能看的地址：
 * 上传时记一笔，第一次遇到不认识的 asset: 时拉一次素材列表（GET /website/assets）。
 */
const state = reactive<{ urls: Record<string, string>; list: AssetDto[]; loaded: boolean }>({ urls: {}, list: [], loaded: false });
let loading: Promise<void> | null = null;

export function rememberAsset(a: AssetDto): void {
  if (a.url) state.urls[String(a.id)] = a.url;
  if (!state.list.some((x) => String(x.id) === String(a.id))) state.list.unshift(a);
}

export async function loadAssets(force = false): Promise<AssetDto[]> {
  if (state.loaded && !force) return state.list;
  if (!loading) {
    loading = (async () => {
      try {
        const api = await websiteApi();
        const list = await api.listAssets();
        state.list = list;
        list.forEach((a) => {
          if (a.url) state.urls[String(a.id)] = a.url;
        });
      } catch {
        // 列表拉不到不影响编辑，只是没有缩略图
      } finally {
        state.loaded = true;
        loading = null;
      }
    })();
  }
  await loading;
  return state.list;
}

// ------------------------------------------------------------------ 平台素材（lib:<id>）

const lib = reactive<Record<string, LibraryItemDto>>({});
const asked = new Set<string>();
let queue: string[] = [];

export function rememberLibrary(items: LibraryItemDto[]): void {
  items.forEach((i) => {
    lib[i.id] = i;
  });
}

/** `lib:<id>` → 平台素材；没缓存的攒一批去问一次（含已下架的），问到后响应式更新 */
export function libraryItemOf(ref: unknown): LibraryItemDto | null {
  const m = /^lib:([a-z0-9][a-z0-9-]{1,62})$/.exec(typeof ref === 'string' ? ref.trim() : '');
  if (!m) return null;
  const id = m[1];
  if (lib[id]) return lib[id];
  if (!asked.has(id)) {
    asked.add(id);
    queue.push(id);
    if (queue.length === 1) {
      setTimeout(async () => {
        const ids = queue;
        queue = [];
        try {
          const api = await websiteApi();
          for (let i = 0; i < ids.length; i += 100) rememberLibrary(await api.libraryResolve(ids.slice(i, i + 100)));
        } catch {
          ids.forEach((x) => asked.delete(x)); // 没有缩略图不影响编辑，下次再问
        }
      }, 30);
    }
  }
  return null;
}

/** 引用 → 可显示地址；不认识的 asset: 触发一次列表加载（返回空串，加载完响应式更新） */
export function displayUrl(ref: string): string {
  const v = (ref || '').trim();
  if (/^https?:\/\//i.test(v)) return v;
  if (v.startsWith('lib:')) return libraryItemOf(v)?.urls.thumb || '';
  const m = /^asset:(.+)$/.exec(v);
  if (m) {
    const url = state.urls[m[1]];
    if (url) return url;
    if (!state.loaded) loadAssets();
    return '';
  }
  return '';
}

export function assetState() {
  return state;
}

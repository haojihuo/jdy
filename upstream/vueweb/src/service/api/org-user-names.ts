import { fetchOrgMembers } from './org';

/** platform user_id → 展示名（姓名） */
let cachedMap: Map<number, string> | null = null;
let loadingPromise: Promise<Map<number, string>> | null = null;

async function fetchAllMemberNameMap(): Promise<Map<number, string>> {
  const map = new Map<number, string>();
  const pageSize = 100;
  let page = 1;
  let total = Infinity;

  while (map.size < total && page <= 50) {
    // eslint-disable-next-line no-await-in-loop -- 分页拉取成员名册
    const res = await fetchOrgMembers({ page, page_size: pageSize });
    total = Number(res.total) || 0;
    const items = res.items || [];
    for (const m of items) {
      const id = Number(m.user_id);
      const name = String(m.display_name || '').trim();
      if (Number.isFinite(id) && id > 0 && name) {
        map.set(id, name);
      }
    }
    if (!items.length) break;
    page += 1;
  }

  return map;
}

/**
 * 拉取当前企业成员，构建 platform user_id → display_name 映射。
 * 无参调用（与待办/发布人等页面用法一致）；结果进程内缓存。
 */
export async function loadPlatformUserNameMap(): Promise<Map<number, string>> {
  if (cachedMap) return cachedMap;
  if (loadingPromise) return loadingPromise;

  loadingPromise = fetchAllMemberNameMap()
    .then((map) => {
      cachedMap = map;
      return map;
    })
    .catch(() => {
      // 名册失败时不阻断待办/详情页；展示仍回退 用户#id
      const empty = new Map<number, string>();
      return empty;
    })
    .finally(() => {
      loadingPromise = null;
    });

  return loadingPromise;
}

/** map 优先；找不到时回退为 用户#id */
export function formatPlatformUserName(
  map: Map<number, string> | null | undefined,
  userId: number | null | undefined,
): string {
  const id = Number(userId);
  if (!Number.isFinite(id) || id <= 0) return '-';
  return map?.get(id) || cachedMap?.get(id) || `用户#${id}`;
}

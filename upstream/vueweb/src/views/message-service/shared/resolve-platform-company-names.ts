import { fetchPlatformCustomerNameLookup } from '@/service/api/platform-customers';

const COMPANY_NAME_CACHE_KEY = 'message-push:company-name-cache';

type NameResolveState = {
  nameById: Map<string, string>;
  missing: Set<string>;
};

function readStorageCache(storage: Storage): Record<string, string> {
  try {
    const raw = storage.getItem(COMPANY_NAME_CACHE_KEY);
    if (!raw) return {};
    const parsed = JSON.parse(raw) as Record<string, string>;
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

function readNameCache(): Record<string, string> {
  return {
    ...readStorageCache(localStorage),
    ...readStorageCache(sessionStorage),
  };
}

function writeNameCache(patch: Record<string, string>) {
  if (!Object.keys(patch).length) return;
  const next = { ...readNameCache(), ...patch };
  const raw = JSON.stringify(next);
  try {
    localStorage.setItem(COMPANY_NAME_CACHE_KEY, raw);
  } catch {
    // ignore
  }
  try {
    sessionStorage.setItem(COMPANY_NAME_CACHE_KEY, raw);
  } catch {
    // ignore
  }
}

/** 创建勾选时写入，详情优先读缓存（跨刷新仍能立刻出公司名） */
export function rememberPlatformCompanyNames(
  items: Array<{ id?: string | number; name?: string }>,
) {
  const patch: Record<string, string> = {};
  for (const item of items) {
    const id = String(item.id ?? '').trim();
    const name = String(item.name ?? '').trim();
    if (id && name) patch[id] = name;
  }
  writeNameCache(patch);
}

function applyNameHits(state: NameResolveState, id: string, name: string) {
  if (!id || !name || !state.missing.has(id)) return;
  state.nameById.set(id, name);
  state.missing.delete(id);
}

/**
 * 仅按缺失 ID 批量查企业名，避免扫描客户目录及其套餐、认证、合同等扩展信息。
 */
async function fillFromPlatformCustomers(state: NameResolveState) {
  if (!state.missing.size) return;
  try {
    // cid=0 is the platform message database, never a customer company ID.
    const missingIds = [...state.missing]
      .filter((id) => /^\d+$/.test(id) && Number(id) > 0)
      .map(Number);
    for (let start = 0; start < missingIds.length; start += 500) {
      // eslint-disable-next-line no-await-in-loop -- API caps each targeted batch at 500 IDs.
      const res = await fetchPlatformCustomerNameLookup({
        company_ids: missingIds.slice(start, start + 500),
      });
      for (const item of res.items || []) {
        applyNameHits(state, String(item.company_id), String(item.company_name || '').trim());
      }
    }
  } catch {
    // 列表失败时保留已解析结果
  }
}

/**
 * 按企业 ID 解析公司名：
 * 1) 创建勾选时的本地缓存
 * 2) company-service 按 ID 批量解析（只返回 ID 和名称）
 */
export async function resolvePlatformCompanyNameMap(
  idsInput: Array<string | number>,
): Promise<Map<string, string>> {
  const ids = idsInput.map((id) => String(id).trim()).filter(Boolean);
  const state: NameResolveState = {
    nameById: new Map<string, string>(),
    missing: new Set<string>(),
  };
  if (!ids.length) return state.nameById;

  const cache = readNameCache();
  for (const id of ids) {
    const cached = String(cache[id] || '').trim();
    if (cached) state.nameById.set(id, cached);
    else state.missing.add(id);
  }

  if (state.missing.size) await fillFromPlatformCustomers(state);

  if (state.nameById.size) {
    const patch: Record<string, string> = {};
    state.nameById.forEach((name, id) => {
      patch[id] = name;
    });
    writeNameCache(patch);
  }

  return state.nameById;
}

function parseIdsCsv(idsCsv?: string): string[] {
  if (!idsCsv?.trim()) return [];
  return idsCsv
    .split(',')
    .map((id) => id.trim())
    .filter(Boolean)
    .slice(0, 500);
}

/** 同步读缓存（打开详情时立刻有名，不必等接口） */
export function peekPlatformCompanyNamesCsv(idsCsv?: string): string {
  const ids = parseIdsCsv(idsCsv);
  if (!ids.length) return '';
  const cache = readNameCache();
  const names = ids.map((id) => String(cache[id] || '').trim()).filter(Boolean);
  if (names.length === ids.length) return names.join('、');
  return '';
}

export async function resolvePlatformCompanyNamesCsv(idsCsv?: string): Promise<string> {
  const ids = parseIdsCsv(idsCsv);
  if (!ids.length) return '';
  const nameById = await resolvePlatformCompanyNameMap(ids);
  return ids
    .map((id) => nameById.get(id) || '')
    .filter(Boolean)
    .join('、');
}

/** 解析失败时不露裸 ID，只给数量提示 */
export function formatUnresolvedEnterpriseIds(idsCsv?: string): string {
  const ids = parseIdsCsv(idsCsv);
  if (!ids.length) return '';
  if (ids.length === 1) return '未知企业';
  return `未知企业（${ids.length} 家）`;
}

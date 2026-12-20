/** 即时展开上限；超过或分页不完整时不得以「全部企业」名义部分发送。 */
export const MAX_PLATFORM_COMPANIES = 500;
const PAGE_SIZE = 50;
const MAX_PAGES = 20;

export type PlatformCustomerCompanyRef = { id: string; name: string };
type Page = { total: number; items: Array<{ company_id: number; company_name: string }> };

export async function collectPlatformCompanyDirectory(
  fetchPage: (query: { page: number; limit: number }) => Promise<Page>,
  max = MAX_PLATFORM_COMPANIES,
  requireComplete = false,
): Promise<PlatformCustomerCompanyRef[]> {
  const out: PlatformCustomerCompanyRef[] = [];
  const seen = new Set<string>();
  let page = 1;
  let total = Number.POSITIVE_INFINITY;

  while (out.length < max && page <= MAX_PAGES && (page - 1) * PAGE_SIZE < total) {
    // eslint-disable-next-line no-await-in-loop -- 目录分页必须按页累加
    const res = await fetchPage({ page, limit: PAGE_SIZE });
    total = Number(res.total);
    if (requireComplete && (!Number.isFinite(total) || total > max)) {
      throw new Error(`全部企业共 ${total} 家，超过即时发送可完整核对的 ${max} 家上限`);
    }
    const items = res.items || [];
    if (!items.length) break;

    for (const item of items) {
      const id = String(item.company_id ?? '').trim();
      if (Number(id) > 0 && !seen.has(id)) {
        seen.add(id);
        out.push({ id, name: String(item.company_name || '').trim() });
        if (out.length >= max) break;
      }
    }

    if (items.length < PAGE_SIZE) break;
    page += 1;
  }

  if (requireComplete && out.length !== total) {
    throw new Error(`企业目录不完整：应有 ${total} 家，实际取得 ${out.length} 家，已取消即时发送`);
  }
  return out;
}

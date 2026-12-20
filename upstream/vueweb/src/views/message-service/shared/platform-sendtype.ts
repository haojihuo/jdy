export const PLATFORM_SENDTYPE_META = '::__meta=';

export type PlatformSendtypeEnterprise = { id: string; name: string };

export function parsePlatformSendtypeMeta(sendtype?: string): {
  kind?: string;
  enterprises: PlatformSendtypeEnterprise[];
} {
  const raw = String(sendtype || '');
  const idx = raw.indexOf(PLATFORM_SENDTYPE_META);
  if (idx < 0) return { enterprises: [] };
  try {
    const encoded = raw.slice(idx + PLATFORM_SENDTYPE_META.length);
    const meta = JSON.parse(decodeURIComponent(encoded)) as {
      kind?: string;
      enterprises?: Array<{ id?: string; name?: string }>;
    };
    const enterprises = (Array.isArray(meta.enterprises) ? meta.enterprises : [])
      .map((item) => ({
        id: String(item.id ?? '').trim(),
        name: String(item.name ?? '').trim(),
      }))
      .filter((item) => item.id);
    return { kind: meta.kind, enterprises };
  } catch {
    return { enterprises: [] };
  }
}

function uniquePositiveIds(ids: string[]): string[] {
  const out: string[] = [];
  const seen = new Set<string>();
  for (const raw of ids) {
    const id = String(raw || '')
      .trim()
      .replace(/^0+(?=\d)/, '');
    if (/^[1-9]\d*$/.test(id) && !seen.has(id)) {
      seen.add(id);
      out.push(id);
    }
  }
  return out;
}

/**
 * 平台推送的目标企业：指定企业只应出现在这些公司的收件箱。
 * cid=0 落库时必须靠 sendcompanyids / sendtype 快照判断，不能把指定企业当成全平台广播。
 */
export function parsePlatformPushTargetCompanies(input: {
  sendcompany?: string;
  sendcompanyids?: string;
  sendtype?: string;
}): { allCompanies: boolean; companyIds: string[] } {
  const sendcompany = String(input.sendcompany || '')
    .trim()
    .toLowerCase();
  if (sendcompany === 'all') {
    return { allCompanies: true, companyIds: [] };
  }

  const csvIds = uniquePositiveIds(
    String(input.sendcompanyids || '')
      .split(',')
      .map((id) => id.trim()),
  );
  const meta = parsePlatformSendtypeMeta(input.sendtype);
  // 任务目标字段是权威来源；快照只用于旧任务缺字段时兜底，不能把已移除的企业加回去。
  const companyIds = csvIds.length
    ? csvIds
    : uniquePositiveIds(meta.enterprises.map((item) => item.id));

  if (companyIds.length) {
    return { allCompanies: false, companyIds };
  }
  // 空快照不能证明是「全部企业」：指定企业但缺少目标 ID 时必须保持未知。
  return { allCompanies: false, companyIds: [] };
}

/** 从任务 sendtype 快照还原公司名（按 sendcompanyids 顺序） */
export function parsePlatformEnterpriseNamesFromSendtype(
  sendtype?: string,
  idsCsv?: string,
): string {
  const list = parsePlatformSendtypeMeta(sendtype).enterprises;
  if (!list.length) return '';
  const nameById = new Map<string, string>();
  for (const item of list) {
    if (item.name) nameById.set(item.id, item.name);
  }
  const ids = String(idsCsv || '')
    .split(',')
    .map((id) => id.trim())
    .filter(Boolean);
  if (ids.length) {
    return ids
      .map((id) => nameById.get(id) || '')
      .filter(Boolean)
      .join('、');
  }
  return [...nameById.values()].join('、');
}

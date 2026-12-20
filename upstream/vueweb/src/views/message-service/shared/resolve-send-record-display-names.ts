/**
 * 发送记录 / 详情批次：企业 ID、人员 adminid → 展示名。
 * 平台端与企业端共用，避免两个 detail-dialog 各写一套。
 *
 * 平台即时推送落库 cid=0，不能只用发送记录上的 cid 还原公司。
 * 平台发送详情不再调用本文件的账号表遍历方法：当前账号归属不能证明历史投递企业。
 */
import { fetchPlatformCustomerAccounts } from '@/service/api/platform-customers';
import { loadPlatformUserNameMap } from '@/service/api/org-user-names';
import { fetchMemberPickerData } from '@/features/member-picker';
import {
  MAX_PLATFORM_COMPANIES,
  listPlatformCustomerCompanies,
} from '../api/list-platform-companies';
import {
  type PlatformRecipientDisplayMaps,
  appendPlatformAccountsToDisplayMaps,
} from './platform-recipient-display-map';
import {
  formatUnresolvedEnterpriseIds,
  peekPlatformCompanyNamesCsv,
  rememberPlatformCompanyNames,
  resolvePlatformCompanyNameMap,
  resolvePlatformCompanyNamesCsv,
} from './resolve-platform-company-names';

export {
  formatUnresolvedEnterpriseIds,
  peekPlatformCompanyNamesCsv,
  rememberPlatformCompanyNames,
  resolvePlatformCompanyNameMap,
  resolvePlatformCompanyNamesCsv,
};

/** 在 map 里按原始 / 数字字符串查名 */
export function lookupDisplayName(
  map: Map<string, string> | undefined,
  id: string | number | null | undefined,
): string | undefined {
  const key = String(id ?? '').trim();
  if (!key || !map?.size) return undefined;
  const direct = map.get(key);
  if (direct) return direct;
  const asNum = Number(key);
  if (Number.isFinite(asNum) && asNum > 0) {
    const byNum = map.get(String(asNum));
    if (byNum) return byNum;
  }
  return undefined;
}

/** 人员展示：有名用名；解析不到不露裸 id */
export function formatPersonDisplayName(
  map: Map<string, string> | undefined,
  id: string | number | null | undefined,
): string {
  const key = String(id ?? '').trim();
  if (!key) return '-';
  return lookupDisplayName(map, key) || '未知人员';
}

/** 企业展示：有名用名；解析不到不露裸 id */
export function formatCompanyDisplayName(
  map: Map<string, string> | undefined,
  id: string | number | null | undefined,
): string {
  const key = String(id ?? '').trim();
  if (!key) return '-';
  return lookupDisplayName(map, key) || '未知企业';
}

function putName(out: Map<string, string>, id: string | number | null | undefined, name: string) {
  const key = String(id ?? '').trim();
  const label = String(name || '').trim();
  if (!key || !label) return;
  out.set(key, label);
  const asNum = Number(key);
  if (Number.isFinite(asNum) && asNum > 0) out.set(String(asNum), label);
}

function normalizePositiveCompanyIds(ids?: Array<string | number>): string[] {
  if (!ids?.length) return [];
  return [
    ...new Set(ids.map((id) => String(id ?? '').trim()).filter((id) => id && Number(id) > 0)),
  ];
}

async function mapInChunks<T>(
  items: T[],
  chunkSize: number,
  mapper: (item: T) => Promise<void>,
): Promise<void> {
  for (let i = 0; i < items.length; i += chunkSize) {
    const chunk = items.slice(i, i + chunkSize);
    // eslint-disable-next-line no-await-in-loop -- 控制跨企业账号并发
    await Promise.all(chunk.map((item) => mapper(item)));
  }
}

/** cid=0 或公司名解析失败时，用账号表里该人所属企业展示 */
export function formatRecipientEnterpriseColumn(params: {
  cid?: string;
  adminId?: string;
  companyNameById?: Map<string, string>;
  companiesByAdminId?: Map<string, string[]>;
  fallbackEnterpriseName?: string;
}): string {
  const cid = String(params.cid ?? '').trim();
  const adminId = String(params.adminId ?? '').trim();
  if (cid && Number(cid) > 0 && lookupDisplayName(params.companyNameById, cid)) {
    return formatCompanyDisplayName(params.companyNameById, cid);
  }
  const fromPerson =
    (params.companiesByAdminId && adminId ? params.companiesByAdminId.get(adminId) : undefined) ||
    [];
  if (fromPerson.length) return fromPerson.join('、');
  // 有明确 user_id 却找不到其所属企业时，不能拿任务目标企业冒充实际收件公司。
  if (!adminId && params.fallbackEnterpriseName) return params.fallbackEnterpriseName;
  if (cid && Number(cid) > 0) return formatCompanyDisplayName(params.companyNameById, cid);
  return '';
}

/**
 * 企业端人员名册：发送记录 adminid 以 platform user_id 为准。
 * iam 与 user_id 数字撞车时（津点点 iam = 张一凡 user_id）禁止混进同一张表，否则详情会显示错人。
 */
export async function resolveCompanyPersonNameMap(): Promise<Map<string, string>> {
  const userIdMap = new Map<string, string>();
  try {
    const byUserId = await loadPlatformUserNameMap();
    byUserId.forEach((name, id) => putName(userIdMap, id, name));
  } catch {
    // ignore
  }
  try {
    const data = await fetchMemberPickerData();
    for (const member of data.members || []) {
      const name = String(member.name || '').trim();
      if (name) {
        if (member.platformUserId && member.platformUserId > 0) {
          putName(userIdMap, member.platformUserId, name);
        }
      }
    }
  } catch {
    // ignore
  }
  return userIdMap;
}

/** @deprecated 仅供旧逻辑兼容；不可用当前账号归属推断历史投递目标。 */
async function fillFromPlatformCustomerAccounts(
  maps: PlatformRecipientDisplayMaps,
  companyIds: string[],
): Promise<void> {
  const ids = companyIds.map((id) => Number(id)).filter((n) => Number.isFinite(n) && n > 0);
  if (!ids.length) return;

  await mapInChunks(ids, 8, async (companyId) => {
    try {
      const accounts = await fetchPlatformCustomerAccounts(companyId);
      if (Number(accounts.company_id) !== companyId) {
        maps.warnings?.push(`企业 ${companyId} 的账号接口返回了其它企业的数据`);
        return;
      }
      if (Number(accounts.summary?.total) !== (accounts.items || []).length) {
        maps.warnings?.push(`企业 ${companyId} 的账号名单数量不一致`);
      }
      appendPlatformAccountsToDisplayMaps(maps, accounts);
    } catch {
      maps.warnings?.push(`企业 ${companyId} 的账号名单读取失败`);
    }
  });
}

/**
 * @deprecated 平台发送详情已停用此方法。历史投递归属应由发送记录明确返回，
 * 不能遍历当前账号表反推；留待移除旧调用时一并清理。
 */
export async function resolvePlatformRecipientDisplayMaps(options?: {
  companyIds?: Array<string | number>;
  allCompanies?: boolean;
}): Promise<PlatformRecipientDisplayMaps> {
  const maps: PlatformRecipientDisplayMaps = {
    personNameById: new Map<string, string>(),
    companyNameById: new Map<string, string>(),
    companiesByAdminId: new Map<string, string[]>(),
    warnings: [],
  };
  try {
    const byUserId = await loadPlatformUserNameMap();
    byUserId.forEach((name, id) => putName(maps.personNameById, id, name));
  } catch {
    // ignore
  }

  let companyIds = normalizePositiveCompanyIds(options?.companyIds);
  if (options?.allCompanies) {
    const companies = await listPlatformCustomerCompanies(MAX_PLATFORM_COMPANIES, {
      requireComplete: true,
    });
    rememberPlatformCompanyNames(companies);
    companyIds = companies.map((item) => item.id);
    for (const item of companies) {
      if (item.name) putName(maps.companyNameById, item.id, item.name);
    }
  }

  await fillFromPlatformCustomerAccounts(maps, companyIds);
  if (maps.companyNameById.size) {
    rememberPlatformCompanyNames(
      [...maps.companyNameById.entries()].map(([id, name]) => ({ id, name })),
    );
  }
  return maps;
}

/**
 * @deprecated 兼容旧调用；平台发送详情不应使用。
 */
export async function resolvePlatformPersonNameMap(options?: {
  companyIds?: Array<string | number>;
  allCompanies?: boolean;
}): Promise<Map<string, string>> {
  const maps = await resolvePlatformRecipientDisplayMaps(options);
  return maps.personNameById;
}

/** 从发送记录收集待解析的 cid / adminid */
export function collectSendRecordIdentityIds(
  records: Array<{ cid?: unknown; adminid?: unknown }>,
): {
  companyIds: string[];
  personIds: string[];
} {
  const companies = new Set<string>();
  const persons = new Set<string>();
  for (const row of records) {
    const cid = String(row.cid ?? '').trim();
    if (cid && Number(cid) > 0) companies.add(cid);
    const adminid = String(row.adminid ?? '').trim();
    if (adminid) persons.add(adminid);
  }
  return { companyIds: [...companies], personIds: [...persons] };
}

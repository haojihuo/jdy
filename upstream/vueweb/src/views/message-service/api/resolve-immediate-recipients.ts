/**
 * 即时推送前解析接收人 adminid。
 * 对齐 forms FormMessageRecipientResolver + apidoc 调云出站：
 * - 企业端全员/组织：GET /api/v1/org/members
 * - 平台端：只从按目标企业 ID 查询的客户账号接口取成员。
 *   组织接口经过网关时 X-Company-Id 会被登录企业覆盖，不能用于跨企业圈人。
 * - 指定人：sendmanids 的 m: / 裸 CSV
 * 平台「此刻」pushmessage 统一 cid=0（平台库）；本文件按企业账号表做创建前完整性
 * 核对与人数预估，实际投递由 crontab 按任务中的企业范围和接收规则一次展开。
 *
 * 注意：选人组件 id 是 iam_user_id；MQTT/站内信 adminid 是 platform user_id。
 * 企业端按人推送前必须把 iam id 映射成 user_id；平台端不得拿此预检结果循环调用。
 */
import { fetchOrgMembers } from '@/service/api/org';
import { fetchPlatformCustomerAccounts } from '@/service/api/platform-customers';
import { fetchMemberPickerData } from '@/features/member-picker';
import { rememberPlatformCompanyNames } from '../shared/resolve-platform-company-names';
import { MAX_PLATFORM_COMPANIES, listPlatformCustomerCompanies } from './list-platform-companies';
import {
  PLATFORM_IMMEDIATE_RECIPIENT_LIMIT,
  selectPlatformImmediateAdminIds,
} from './platform-immediate-admin-ids';
import {
  selectPlatformAccountRecipients,
  validatePlatformAccountRoster,
} from './platform-account-recipients';
import { extractAdminIdsFromSendmanids } from './push-message';

const ADMIN_ID_RE = /^[a-zA-Z0-9_-]+$/;
/** 即时推送按平台 user_id 去重后的人数上限（圈人仍按企业账号表展开）。 */
const RECIPIENT_LIMIT = PLATFORM_IMMEDIATE_RECIPIENT_LIMIT;
const MAX_ORG_PAGES = 50;
const ACCOUNT_FETCH_CHUNK = 8;

/** 平台即时推送解析结果（推送时统一 cid=0；cid 仅作展开来源标记） */
export interface ImmediatePushRecipient {
  adminId: string;
  cid: string;
  companyName?: string;
  displayName?: string;
  permissionLevel?: string;
}

export interface ResolveImmediateRecipientsResult {
  adminIds: string[];
  /** 已完整读取的目标企业 ID（包括没有接收人的空企业）。 */
  companyIds?: string[];
  /** 平台端展开明细（推送勿再用每人 cid，一律 0） */
  recipients: ImmediatePushRecipient[];
  warnings: string[];
  /** 平台即时发送的阻断原因；非空时不得创建并发送任务 */
  errors?: string[];
}

function sanitizeAdminIds(ids: string[]): { adminIds: string[]; truncated: boolean } {
  const out: string[] = [];
  const seen = new Set<string>();
  let truncated = false;
  for (const raw of ids) {
    const id = String(raw ?? '').trim();
    if (id && ADMIN_ID_RE.test(id) && !seen.has(id)) {
      seen.add(id);
      if (out.length >= RECIPIENT_LIMIT) {
        truncated = true;
      } else {
        out.push(id);
      }
    }
  }
  return { adminIds: out, truncated };
}

function sanitizeRecipients(list: ImmediatePushRecipient[]): ImmediatePushRecipient[] {
  const out: ImmediatePushRecipient[] = [];
  const seen = new Set<string>();
  for (const item of list) {
    const adminId = String(item.adminId ?? '').trim();
    const cid = String(item.cid ?? '').trim();
    if (adminId && ADMIN_ID_RE.test(adminId) && cid && Number(cid) > 0) {
      const key = `${cid}:${adminId}`;
      if (!seen.has(key)) {
        seen.add(key);
        out.push({
          adminId,
          cid,
          companyName: item.companyName,
          displayName: item.displayName,
          permissionLevel: item.permissionLevel,
        });
      }
    }
  }
  return out;
}

function parseDeptIds(sendmandeptid?: string, sendmanids?: string): string[] {
  const ids = new Set<string>();
  for (const part of String(sendmandeptid ?? '')
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean)) {
    ids.add(part);
  }
  const structured = String(sendmanids ?? '').trim();
  if (structured.includes('d:')) {
    const fromStructured = structured
      .split(';')
      .map((chunk) => chunk.trim())
      .filter((part) => part.startsWith('d:'))
      .flatMap((part) =>
        part
          .slice(2)
          .split(',')
          .map((s) => s.trim())
          .filter(Boolean),
      );
    for (const id of fromStructured) ids.add(id);
  }
  return [...ids];
}

function receiveTargetsToPermissionLevel(receiveTargets: string): string | undefined {
  const raw = receiveTargets.trim();
  if (raw === 'super_admin_only') return 'super_admin';
  if (raw === 'super_admin_and_admin') return 'super_admin,admin';
  if (raw === 'all_staff') return undefined;
  return 'super_admin,admin';
}

async function listOrgMemberUserIds(params: {
  deptId?: number;
  permissionLevel?: string;
}): Promise<string[]> {
  const pageSize = 100;
  const first = await fetchOrgMembers({
    dept_id: params.deptId,
    permission_level: params.permissionLevel,
    page: 1,
    page_size: pageSize,
  });
  const items = [...(first.items || [])];
  const total = Number(first.total);
  if (!Number.isInteger(total) || total < 0 || total > MAX_ORG_PAGES * pageSize) {
    throw new Error('企业成员目录超过即时发送安全上限或返回了无效总数');
  }
  if (items.length < total && items.length >= pageSize) {
    const pages = Math.min(MAX_ORG_PAGES, Math.ceil(total / pageSize));
    const rest = await Promise.all(
      Array.from({ length: pages - 1 }, (_, i) =>
        fetchOrgMembers({
          dept_id: params.deptId,
          permission_level: params.permissionLevel,
          page: i + 2,
          page_size: pageSize,
        }),
      ),
    );
    for (const page of rest) items.push(...(page.items || []));
  }
  if (items.length !== total)
    throw new Error(`企业成员目录不完整：应有 ${total} 人，实得 ${items.length} 人`);
  if (items.some((member) => !(Number(member.user_id) > 0))) {
    throw new Error('企业成员目录有人缺少平台 user_id，不能用组织成员 ID 代替发送');
  }
  const sanitized = sanitizeAdminIds(items.map((member) => String(member.user_id)));
  if (sanitized.truncated) throw new Error(`即时接收人数超过 ${RECIPIENT_LIMIT} 人上限`);
  return sanitized.adminIds;
}

async function listAllPlatformCompanyIds(): Promise<string[]> {
  const companies = await listPlatformCustomerCompanies(MAX_PLATFORM_COMPANIES, {
    requireComplete: true,
  });
  rememberPlatformCompanyNames(companies);
  return companies.map((item) => item.id);
}

async function collectOrgDeptMemberIds(deptIds: string[], warnings: string[]): Promise<string[]> {
  const ids: string[] = [];
  await deptIds.reduce(async (prev, deptId) => {
    await prev;
    const n = Number(deptId);
    if (!Number.isFinite(n) || n <= 0) return;
    const members = await listOrgMemberUserIds({ deptId: n });
    ids.push(...members);
    if (!members.length) warnings.push(`部门 ${deptId} 下未拉到成员`);
  }, Promise.resolve());
  return ids;
}

/**
 * 企业端：按 sendmantype 展开即时接收人（不依赖 crontab 到点写回 sendmanids）。
 */
export async function resolveCompanyImmediateAdminIds(input: {
  sendmantype?: string;
  sendmanids?: string;
  sendmandeptid?: string;
}): Promise<ResolveImmediateRecipientsResult> {
  const warnings: string[] = [];
  const errors: string[] = [];
  const type = String(input.sendmantype || 'specifial').trim() || 'specifial';
  const ids: string[] = [...extractAdminIdsFromSendmanids(input.sendmanids)];

  try {
    if (type === 'all') {
      const all = await listOrgMemberUserIds({});
      ids.push(...all);
      if (!all.length) errors.push('未能拉取企业全员名单');
    }

    if (type === 'organization' || type === 'form') {
      const deptIds = parseDeptIds(input.sendmandeptid, input.sendmanids);
      if (!deptIds.length && type === 'organization') {
        errors.push('未配置部门，无法按组织展开接收人');
      }
      ids.push(...(await collectOrgDeptMemberIds(deptIds, warnings)));
    }

    if (type === 'form') {
      errors.push('表单成员字段依赖单据实例，不能即时完整发送');
    }
  } catch (err) {
    errors.push(err instanceof Error ? err.message : '解析企业接收人失败');
  }

  // sendmanids 已在创建时改成 platform user_id；全员/组织接口也是 user_id。必须 preferPlatform，禁止再当 iam 映射。
  const mapped = await mapIdsToPlatformPushAdminIdsDetailed(ids, { preferPlatformUserId: true });
  if (mapped.unmappedIds.length) {
    errors.push(`${mapped.unmappedIds.length} 人缺少平台 user_id，已阻断部分发送`);
  }
  const { adminIds, truncated } = sanitizeAdminIds(mapped.adminIds);
  if (truncated) {
    errors.push(`即时发送人数超过 ${RECIPIENT_LIMIT} 人上限，已阻断部分发送`);
  }
  if (!adminIds.length) errors.push('未解析到可即时推送的接收人');
  return { adminIds, recipients: [], warnings, errors };
}

export type MapPushAdminIdsResult = {
  adminIds: string[];
  /** 仍是 iam id、没有 platformUserId，推了收件箱也对不上登录用户 */
  unmappedIds: string[];
  /** 原始选人 id → platform user_id（仅映射成功） */
  mappedByRaw: Record<string, string>;
};

export type MapPushAdminIdsOptions = {
  /**
   * true：入参已是 platform user_id（落库后再解析、定时回放）。
   * 若「张一凡.user_id」=「津点点.iam」，必须先认 user_id，否则会二次映射成津点点。
   * false（默认）：入参来自选人组件 iam id，必须先 iam→user_id。
   */
  preferPlatformUserId?: boolean;
};

/**
 * iam_user_id / 已是 user_id → 推送用的 platform user_id。
 * 选人组件存 iam id；pushmessage / MQTT / mymessagelist 认 user_id。
 * 撞号时用 preferPlatformUserId 区分「选人首次映射」与「已落库再解析」。
 */
export async function mapIdsToPlatformPushAdminIdsDetailed(
  ids: string[],
  options?: MapPushAdminIdsOptions,
): Promise<MapPushAdminIdsResult> {
  const preferPlatform = Boolean(options?.preferPlatformUserId);
  const raw = [...new Set(ids.map((id) => String(id ?? '').trim()).filter(Boolean))];
  if (!raw.length) return { adminIds: [], unmappedIds: [], mappedByRaw: {} };
  try {
    const data = await fetchMemberPickerData();
    const iamToUser = new Map<string, string>();
    const userIds = new Set<string>();
    const iamIds = new Set<string>();
    for (const member of data.members || []) {
      const iam = String(member.id ?? '').trim();
      if (iam) iamIds.add(iam);
      const userId =
        member.platformUserId && member.platformUserId > 0 ? String(member.platformUserId) : '';
      if (userId) {
        userIds.add(userId);
        if (iam) iamToUser.set(iam, userId);
      }
    }
    const adminIds: string[] = [];
    const unmappedIds: string[] = [];
    const mappedByRaw: Record<string, string> = {};

    const resolveOneId = (id: string) => {
      if (preferPlatform) {
        if (userIds.has(id)) return id;
        return iamToUser.get(id) || '';
      }
      const mapped = iamToUser.get(id);
      if (mapped) return mapped;
      if (userIds.has(id) && !iamIds.has(id)) return id;
      return '';
    };

    for (const id of raw) {
      const next = resolveOneId(id);
      if (next) {
        mappedByRaw[id] = next;
        adminIds.push(next);
      } else {
        unmappedIds.push(id);
      }
    }
    return { adminIds, unmappedIds, mappedByRaw };
  } catch {
    return { adminIds: [], unmappedIds: raw, mappedByRaw: {} };
  }
}

export async function mapIdsToPlatformPushAdminIds(ids: string[]): Promise<string[]> {
  const { adminIds } = await mapIdsToPlatformPushAdminIdsDetailed(ids);
  return adminIds;
}

async function collectPlatformRecipients(params: {
  companyIds: string[];
  permissionLevel?: string;
  warnings: string[];
  errors: string[];
}): Promise<ImmediatePushRecipient[]> {
  const allowed = params.permissionLevel
    ? new Set(
        params.permissionLevel
          .split(',')
          .map((s) => s.trim())
          .filter(Boolean),
      )
    : null;
  const list: ImmediatePushRecipient[] = [];
  const results: Array<{
    companyId: string;
    accounts: Awaited<ReturnType<typeof fetchPlatformCustomerAccounts>> | null;
    accountsError: string | null;
  }> = [];

  for (let i = 0; i < params.companyIds.length; i += ACCOUNT_FETCH_CHUNK) {
    const chunk = params.companyIds.slice(i, i + ACCOUNT_FETCH_CHUNK);
    // eslint-disable-next-line no-await-in-loop -- 控制跨企业账号并发，避免一次打满目录
    const chunkResults = await Promise.all(
      chunk.map(async (companyId) => {
        let accounts: Awaited<ReturnType<typeof fetchPlatformCustomerAccounts>> | null = null;
        let accountsError: string | null = null;
        try {
          accounts = await fetchPlatformCustomerAccounts(Number(companyId));
        } catch (err) {
          accountsError = err instanceof Error ? err.message : 'unknown';
        }
        return { companyId, accounts, accountsError };
      }),
    );
    results.push(...chunkResults);
  }

  for (const item of results) {
    const companyName = String(item.accounts?.company_name || '').trim();
    const companyLabel = companyName || '未知企业';
    const rosterError = item.accountsError
      ? null
      : validatePlatformAccountRoster(item.companyId, item.accounts);
    if (item.accountsError) {
      params.errors.push(`企业 ${item.companyId} 账号拉取失败：${item.accountsError}`);
    } else if (rosterError) {
      params.errors.push(rosterError);
    } else {
      const selected = selectPlatformAccountRecipients(item.companyId, item.accounts, allowed);
      list.push(...selected);
      if (!selected.length) params.warnings.push(`${companyLabel} 未解析到符合接收对象的企业账号`);
    }
  }
  return list;
}

/**
 * 平台端：按企业范围 + receiveTargets 展开即时接收人 adminId（推送统一 cid=0）。
 */
export async function resolvePlatformImmediateAdminIds(input: {
  enterpriseScope: string;
  enterpriseIds: string[];
  receiveTargets: string;
}): Promise<ResolveImmediateRecipientsResult> {
  const warnings: string[] = [];
  const errors: string[] = [];
  const permissionLevel = receiveTargetsToPermissionLevel(input.receiveTargets);
  let companyIds = (input.enterpriseIds || [])
    .map((id) => String(id).trim())
    .filter((id) => Number(id) > 0);

  try {
    if (input.enterpriseScope === 'all') {
      companyIds = await listAllPlatformCompanyIds();
      if (!companyIds.length) errors.push('未能拉取平台企业列表');
    } else if (!companyIds.length) {
      errors.push('未选择企业，无法解析接收人');
      return { adminIds: [], recipients: [], warnings, errors };
    }

    const recipients = sanitizeRecipients(
      await collectPlatformRecipients({ companyIds, permissionLevel, warnings, errors }),
    );
    rememberPlatformCompanyNames(
      recipients.map((item) => ({ id: item.cid, name: item.companyName })),
    );
    const { adminIds, overLimit } = selectPlatformImmediateAdminIds(recipients);
    if (overLimit) {
      errors.push(`唯一接收人超过 ${RECIPIENT_LIMIT} 人，已取消即时发送，避免只发送一部分`);
    }
    if (!adminIds.length) {
      errors.push('未解析到可即时推送的接收人');
    }
    return {
      adminIds: errors.length ? [] : adminIds,
      companyIds,
      recipients: errors.length ? [] : recipients,
      warnings,
      errors,
    };
  } catch (err) {
    return {
      adminIds: [],
      recipients: [],
      warnings,
      errors: [err instanceof Error ? err.message : '解析平台接收人失败'],
    };
  }
}

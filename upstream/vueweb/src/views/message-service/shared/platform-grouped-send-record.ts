import type { SendRecordItem } from '../api/send-record';

export interface PlatformSendRecordSummary {
  batches: number;
  success_users: number;
  success_deliveries: number;
  sent: number;
  failed: number;
  skipped: number;
  read: number;
  unread: number;
  target_companies: number;
  legacy_records: number;
  failed_companies: Array<{
    batch_id?: string | null;
    company_id?: number | string;
    error?: string;
  }>;
}

export interface PlatformGroupedDelivery {
  /** 仅当后端明确给出投递归属时才用于匹配企业。 */
  target_company_id?: number | string | null;
  batch_id?: string | null;
  trigger?: string | null;
  sent_at?: string | null;
  channel?: string | null;
  status?: string | null;
  error?: string | null;
  recordid?: number | string | null;
  used?: number | string | null;
  usedtime?: string | null;
  confirmend?: number | string | null;
  confirmendtime?: string | null;
}

export interface PlatformGroupedUser {
  user_id: number | string;
  iam_user_id?: number | string | null;
  user_name?: string | null;
  snapshot?: boolean;
  companies?: Array<{
    company_id: number | string;
    company_name?: string | null;
    user_name?: string | null;
    role?: string | null;
  }>;
  deliveries?: PlatformGroupedDelivery[];
}

export interface PlatformGroupedSendRecordPage {
  list: PlatformGroupedUser[];
  total: number;
  page: number;
  summary: PlatformSendRecordSummary;
}

const ROLE_LABELS: Record<string, string> = {
  super_admin: '超级管理员',
  admin: '管理员',
  employee: '员工',
};

export function formatPlatformCompanyRole(role: string | null | undefined): string {
  const value = String(role || '').trim();
  return ROLE_LABELS[value] || value || '身份待核实';
}

type PlatformGroupedCompany = NonNullable<PlatformGroupedUser['companies']>[number];

function isPositiveCompanyId(value: unknown): value is string {
  const id = String(value ?? '').trim();
  return /^\d+$/.test(id) && Number(id) > 0;
}

function companyById(
  companies: PlatformGroupedCompany[],
  companyId: string,
): PlatformGroupedCompany | null {
  return companies.find((company) => String(company.company_id) === companyId) || null;
}

function companyStub(companyId: string): PlatformGroupedCompany {
  return {
    company_id: companyId,
    company_name: null,
    user_name: null,
    role: null,
  };
}

/** 单批次可使用发送时命中企业快照；跨批次时不能把汇总企业名单分配到每条投递。 */
export function deliveryTargetCompanies(
  user: PlatformGroupedUser,
  delivery: PlatformGroupedDelivery,
): PlatformGroupedCompany[] {
  const targetId = String(delivery.target_company_id ?? '').trim();
  if (isPositiveCompanyId(targetId)) {
    return (user.companies || []).filter((company) => String(company.company_id) === targetId);
  }
  const deliveries = user.deliveries || [];
  const batchIds = deliveries.map((item) => String(item.batch_id || '').trim());
  const oneKnownBatch = Boolean(batchIds[0]) && batchIds.every((id) => id === batchIds[0]);
  return deliveries.length === 1 || oneKnownBatch ? user.companies || [] : [];
}

/**
 * 自动消息明细只认「一家」归属企业：
 * 1) 投递 target_company_id
 * 2) 账号快照只有一家
 * 3) 当前批次只涉及一家企业
 * 多家且无明确归属时返回 null，避免硬拼名单。
 */
export function resolveAutoDeliveryCompany(
  user: PlatformGroupedUser,
  delivery: PlatformGroupedDelivery,
  batchCompanyIds: Array<string | number> = [],
): PlatformGroupedCompany | null {
  const snapshot = user.companies || [];
  const targetId = String(delivery.target_company_id ?? '').trim();
  if (isPositiveCompanyId(targetId)) {
    return companyById(snapshot, targetId) || companyStub(targetId);
  }
  if (snapshot.length === 1) return snapshot[0]!;
  const batchIds = [
    ...new Set(
      batchCompanyIds.map((id) => String(id ?? '').trim()).filter((id) => isPositiveCompanyId(id)),
    ),
  ];
  if (batchIds.length === 1) {
    const id = batchIds[0]!;
    return companyById(snapshot, id) || companyStub(id);
  }
  return null;
}

/** 投递条数与企业身份行数是两种口径；此处只展示后端实际投递记录数。 */
export function formatPlatformDeliveryCount(summary: PlatformSendRecordSummary): string {
  const failed = summary.failed > 0 ? `，失败 ${summary.failed} 项` : '';
  const skipped = summary.skipped > 0 ? `，跳过 ${summary.skipped} 项` : '';
  return `成功投递 ${summary.success_deliveries} 条${failed}${skipped}`;
}

/** 姓名和身份一并展示；可传入单家企业，避免把多家角色糊成一串。 */
export function formatPlatformGroupedRecipient(
  user: PlatformGroupedUser,
  company?: PlatformGroupedCompany,
): string {
  const localName = String(company?.user_name || '').trim();
  const name =
    (localName && !/^\d+$/.test(localName) ? localName : '') ||
    String(user.user_name || '').trim() ||
    `用户 ID ${user.user_id}`;
  const roleRaw = String(company?.role || '').trim();
  if (roleRaw) {
    return `${name}（${formatPlatformCompanyRole(roleRaw)}）`;
  }
  const roles = [
    ...new Set(
      (user.companies || [])
        .map((item) => String(item.role || '').trim())
        .filter(Boolean)
        .map((role) => ROLE_LABELS[role] || role),
    ),
  ];
  return roles.length ? `${name}（${roles.join('、')}）` : name;
}

function nonnegativeInteger(value: unknown): number | null {
  const num = Number(value);
  return value !== null &&
    value !== undefined &&
    String(value).trim() !== '' &&
    Number.isSafeInteger(num) &&
    num >= 0
    ? num
    : null;
}

/** 新版详情必须有 group=user、list、summary；格式异常时显错，不伪装成空记录。 */
export function parsePlatformGroupedSendRecordPage(
  raw: unknown,
): PlatformGroupedSendRecordPage | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const data = raw as Record<string, unknown>;
  if (data.group !== 'user' || !Array.isArray(data.list)) return null;
  const total = nonnegativeInteger(data.total);
  if (total === null || total < data.list.length) return null;
  if (!data.summary || typeof data.summary !== 'object' || Array.isArray(data.summary)) return null;
  const source = data.summary as Record<string, unknown>;
  const successUsers = nonnegativeInteger(source.success_users);
  const successDeliveries = nonnegativeInteger(source.success_deliveries);
  if (successUsers === null || successDeliveries === null) return null;
  const requiredCounts = [
    'batches',
    'sent',
    'failed',
    'skipped',
    'read',
    'unread',
    'target_companies',
    'legacy_records',
  ];
  if (requiredCounts.some((key) => nonnegativeInteger(source[key]) === null)) return null;
  const count = (key: string) => nonnegativeInteger(source[key])!;
  const list = data.list as PlatformGroupedUser[];
  if (
    list.some(
      (user) =>
        !user ||
        !String(user.user_id ?? '').trim() ||
        !Array.isArray(user.deliveries) ||
        (user.companies !== undefined && !Array.isArray(user.companies)) ||
        user.deliveries.some((delivery) => !delivery || typeof delivery !== 'object'),
    )
  ) {
    return null;
  }
  return {
    list,
    total,
    page: nonnegativeInteger(data.page) || 1,
    summary: {
      batches: count('batches'),
      success_users: successUsers,
      success_deliveries: successDeliveries,
      sent: count('sent'),
      failed: count('failed'),
      skipped: count('skipped'),
      read: count('read'),
      unread: count('unread'),
      target_companies: count('target_companies'),
      legacy_records: count('legacy_records'),
      failed_companies: Array.isArray(source.failed_companies) ? source.failed_companies : [],
    },
  };
}

function userDisplayName(user: PlatformGroupedUser): string {
  const top = String(user.user_name || '').trim();
  if (top && !/^\d+$/.test(top)) return top;
  const names = [
    ...new Set(
      (user.companies || [])
        .map((company) => String(company.user_name || '').trim())
        .filter((name) => name && !/^\d+$/.test(name)),
    ),
  ];
  return names.length === 1 ? names[0]! : '';
}

function deliveryFields(delivery: PlatformGroupedDelivery): Partial<SendRecordItem> {
  return {
    recordid: delivery.recordid ?? undefined,
    batch_id: delivery.batch_id,
    timer: delivery.sent_at || undefined,
    status: delivery.status || undefined,
    error: delivery.error || undefined,
    used: delivery.used ?? undefined,
    usedtime: delivery.usedtime || undefined,
    confirmend: delivery.confirmend ?? undefined,
    confirmendtime: delivery.confirmendtime || undefined,
  };
}

/**
 * 一条后端投递只生成一行。companies 是发送时命中企业的身份快照，
 * 缺少投递与企业的关联字段时不能将其与 deliveries 做笛卡尔积。
 */
export function flattenPlatformGroupedUsers(users: PlatformGroupedUser[]): SendRecordItem[] {
  return users.flatMap((user, userIndex) => {
    const userId = String(user.user_id).trim();
    const fallbackName = userDisplayName(user);
    return (user.deliveries || []).map((delivery, deliveryIndex) => {
      const targetCompanyId = String(delivery.target_company_id ?? '').trim();
      const explicitCompanyIds =
        /^\d+$/.test(targetCompanyId) && Number(targetCompanyId) > 0 ? [targetCompanyId] : [];
      const matchedCompanies = deliveryTargetCompanies(user, delivery);
      const singleCompany = matchedCompanies.length === 1 ? matchedCompanies[0] : undefined;
      const roleRaw = String(singleCompany?.role || '').trim();
      return {
        id: String(delivery.recordid ?? `group-${userIndex}-${deliveryIndex}`),
        adminid: userId,
        recipient_name: fallbackName || undefined,
        recipient_role: roleRaw ? ROLE_LABELS[roleRaw] || roleRaw : undefined,
        associated_companies: user.companies || [],
        target_companies: matchedCompanies.map((company) => ({
          company_id: company.company_id,
          company_name: company.company_name,
        })),
        target_company_id: explicitCompanyIds[0] || undefined,
        ...deliveryFields(delivery),
      };
    });
  });
}

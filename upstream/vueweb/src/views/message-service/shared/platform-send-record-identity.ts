/**
 * 平台发送记录的 cid=0 表示存储库，不能当成目标企业。
 * 详情只使用记录明确返回的投递身份，不遍历全平台企业账号反推。
 */
export type PlatformSendRecordIdentityFields = {
  cid?: string | number;
  /** 去重投递给同一平台用户时，保留其本次命中的全部目标企业。 */
  target_companies?: Array<{
    company_id: string | number;
    company_name?: string | null;
  }>;
  target_company_id?: string | number;
  target_cid?: string | number;
  recipient_company_id?: string | number;
  target_company_name?: string;
  recipient_company_name?: string;
  recipient_name?: string;
  admin_name?: string;
  receive_name?: string;
};

export type SpecifiedCompanyRoster = {
  companyId: string;
  companyName: string;
  userIds: Set<string>;
  namesByUserId: Map<string, string>;
};

/** 仅单家指定企业可回查当前账号；全企业/多企业不能据此猜历史投递企业。 */
export function buildSpecifiedCompanyRoster(
  taskCompanyIds: string,
  roster: {
    company_id: number;
    company_name: string;
    items: Array<{ user_id: number; display_name: string | null }>;
  },
): SpecifiedCompanyRoster | null {
  const ids = taskCompanyIds
    .split(',')
    .map((id) => id.trim())
    .filter(Boolean);
  if (ids.length !== 1 || !/^\d+$/.test(ids[0]!) || Number(ids[0]) !== roster.company_id) {
    return null;
  }
  const userIds = new Set<string>();
  const namesByUserId = new Map<string, string>();
  for (const item of roster.items) {
    const id = Number(item.user_id);
    const name = String(item.display_name || '').trim();
    if (id > 0) {
      userIds.add(String(id));
      if (name) namesByUserId.set(String(id), name);
    }
  }
  return {
    companyId: ids[0]!,
    companyName: String(roster.company_name || '').trim(),
    userIds,
    namesByUserId,
  };
}

export function pickPlatformRecordTargetCompanyIds(
  record: PlatformSendRecordIdentityFields,
): string[] {
  const explicit = (record.target_companies || [])
    .map((item) => String(item.company_id ?? '').trim())
    .filter((id) => /^\d+$/.test(id) && Number(id) > 0)
    .map((id) => String(Number(id)));
  if (explicit.length) return [...new Set(explicit)];

  const candidates = [
    record.target_company_id,
    record.target_cid,
    record.recipient_company_id,
    record.cid,
  ];
  for (const value of candidates) {
    const id = String(value ?? '').trim();
    if (/^\d+$/.test(id) && Number(id) > 0) return [String(Number(id))];
  }
  return [];
}

export function pickPlatformRecordTargetCompanyId(
  record: PlatformSendRecordIdentityFields,
): string {
  return pickPlatformRecordTargetCompanyIds(record)[0] || '';
}

export function pickPlatformRecordCompanyName(record: PlatformSendRecordIdentityFields): string {
  const names = [
    ...new Set(
      (record.target_companies || [])
        .map((item) => String(item.company_name || '').trim())
        .filter(Boolean),
    ),
  ];
  if (names.length) return names.join('、');
  return String(record.target_company_name || record.recipient_company_name || '').trim();
}

export function pickPlatformRecordRecipientName(record: PlatformSendRecordIdentityFields): string {
  const name = String(
    record.recipient_name || record.admin_name || record.receive_name || '',
  ).trim();
  return /^\d+$/.test(name) ? '' : name;
}

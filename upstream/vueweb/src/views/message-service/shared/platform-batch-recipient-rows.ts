export interface PlatformBatchCompanyIdentity {
  id: string;
  name: string;
  role: string;
  accountName: string;
  isTarget: boolean;
}

export interface PlatformBatchRecipientSource {
  id: string;
  adminId?: string;
  accountName: string;
  targetCompanyIds?: string[];
  targetCompanyNames?: Record<string, string>;
  associatedCompanies?: PlatformBatchCompanyIdentity[];
}

export type PlatformBatchCompanyDisplayRow<T extends PlatformBatchRecipientSource> = T & {
  displayKey: string;
  companyId: string;
  companyName: string;
  companyRole: string;
  companyMatchKnown: boolean;
  accountDisplayName: string;
};

/** 企业主行：一家企业下挂本批命中的接收账号（同一投递可出现在多家企业下核对）。 */
export interface PlatformBatchEnterpriseRow<
  T extends PlatformBatchRecipientSource = PlatformBatchRecipientSource,
> {
  displayKey: string;
  companyId: string;
  companyName: string;
  companyMatchKnown: boolean;
  accounts: Array<{
    deliveryId: string;
    adminId?: string;
    accountName: string;
    role: string;
    source: T;
  }>;
}

/** 同一条站内信命中多家企业时，按企业身份拆开（供企业分组与核对用）。 */
export function expandPlatformBatchRecipientRows<T extends PlatformBatchRecipientSource>(
  recipients: T[],
): Array<PlatformBatchCompanyDisplayRow<T>> {
  return recipients.flatMap((recipient, recipientIndex) => {
    const targetIds = [...new Set(recipient.targetCompanyIds || [])];
    const knownTargets = targetIds.map(
      (id) =>
        recipient.associatedCompanies?.find((company) => company.id === id) || {
          id,
          name: recipient.targetCompanyNames?.[id] || `企业 ID ${id}`,
          role: '身份待核实',
          accountName: recipient.accountName,
          isTarget: true,
        },
    );
    const companies = knownTargets.length
      ? knownTargets
      : [
          {
            id: '',
            name: '本批目标企业待核实',
            role: '身份待核实',
            accountName: recipient.accountName,
            isTarget: false,
          },
        ];
    return companies.map((company, companyIndex) => ({
      ...recipient,
      displayKey: `${recipient.id}-${recipientIndex}-${company.id || companyIndex}`,
      companyId: company.id,
      companyName: company.name,
      companyRole: company.role,
      companyMatchKnown: company.isTarget,
      accountDisplayName: company.accountName || recipient.accountName || '账号显示名未提供',
    }));
  });
}

/** 推送明细按企业聚合；已读/未读统计仍只看原始投递条数。 */
export function groupPlatformBatchRecipientsByEnterprise<T extends PlatformBatchRecipientSource>(
  recipients: T[],
): Array<PlatformBatchEnterpriseRow<T>> {
  const order: string[] = [];
  const map = new Map<string, PlatformBatchEnterpriseRow<T>>();

  for (const company of expandPlatformBatchRecipientRows(recipients)) {
    const key = company.companyId || `unknown:${company.companyName}`;
    let row = map.get(key);
    if (!row) {
      row = {
        displayKey: `enterprise-${key}`,
        companyId: company.companyId,
        companyName: company.companyName,
        companyMatchKnown: company.companyMatchKnown,
        accounts: [],
      };
      map.set(key, row);
      order.push(key);
    }
    row.accounts.push({
      deliveryId: company.id,
      adminId: company.adminId,
      accountName: company.accountDisplayName,
      role: company.companyRole,
      source: company,
    });
  }

  return order.map((key) => map.get(key)!);
}

/** 仅按企业名或账号搜索，保留原始投递行（不按企业膨胀条数）。 */
export function filterPlatformBatchRecipients<T extends PlatformBatchRecipientSource>(
  recipients: T[],
  keyword: string,
): T[] {
  const needle = keyword.trim().toLocaleLowerCase();
  if (!needle) return recipients;
  return recipients.filter((recipient) =>
    expandPlatformBatchRecipientRows([recipient]).some((company) =>
      [company.companyName, company.accountDisplayName, recipient.adminId, recipient.accountName]
        .join(' ')
        .toLocaleLowerCase()
        .includes(needle),
    ),
  );
}

export function enterpriseRowNeedsExpand(row: PlatformBatchEnterpriseRow): boolean {
  return row.accounts.length > 1;
}

export function formatEnterpriseAccountScope(row: PlatformBatchEnterpriseRow): string {
  if (row.accounts.length === 1) {
    return row.accounts[0]!.accountName || '账号显示名未提供';
  }
  return `${row.accounts.length} 个账号`;
}

export function formatEnterpriseRoleScope(row: PlatformBatchEnterpriseRow): string {
  if (row.accounts.length === 1) return row.accounts[0]!.role || '待核实';
  const roles = [
    ...new Set(row.accounts.map((account) => account.role).filter((role) => Boolean(role))),
  ];
  if (roles.length === 1) return roles[0]!;
  return roles.length ? '多个角色' : '待核实';
}

/** 企业主行阅读概况；多账号时汇总，不写「展开查看」。 */
export function formatEnterpriseReadSummary(
  row: PlatformBatchEnterpriseRow,
  isRead: (account: PlatformBatchEnterpriseRow['accounts'][number]) => boolean = (account) =>
    String((account.source as { readStatus?: string }).readStatus || '') === 'read',
): string {
  if (!row.accounts.length) return '—';
  if (row.accounts.length === 1) return isRead(row.accounts[0]!) ? '已读' : '未读';
  let read = 0;
  let unread = 0;
  for (const account of row.accounts) {
    if (isRead(account)) read += 1;
    else unread += 1;
  }
  const parts: string[] = [];
  if (read) parts.push(`已读 ${read}`);
  if (unread) parts.push(`未读 ${unread}`);
  return parts.join(' · ') || '—';
}

/** @deprecated 账号主表旧口径；推送明细已改企业主行。 */
export function formatPlatformBatchCompanyScope(recipient: PlatformBatchRecipientSource): string {
  if (!recipient.targetCompanyIds?.length) return '目标企业待核实';
  const companies = expandPlatformBatchRecipientRows([recipient]);
  if (companies.length === 1) return companies[0]!.companyName;
  return `${companies.length} 家企业（展开查看）`;
}

/** @deprecated 账号主表旧口径；推送明细已改企业主行。 */
export function formatPlatformBatchCompanyRole(recipient: PlatformBatchRecipientSource): string {
  if (!recipient.targetCompanyIds?.length) return '待核实';
  const companies = expandPlatformBatchRecipientRows([recipient]);
  return companies.length === 1 ? companies[0]!.companyRole : '展开查看';
}

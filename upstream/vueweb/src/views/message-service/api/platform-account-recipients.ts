import type { PlatformCustomerAccountsDto } from '@/service/api/platform-customers';

export interface PlatformAccountRecipient {
  adminId: string;
  cid: string;
  companyName?: string;
  displayName?: string;
  permissionLevel?: string;
}

/** 返回账号名册缺口；仅客户端可核对的字段，服务端吞异常返回合法空名册仍须服务端修复。 */
export function validatePlatformAccountRoster(
  companyId: string,
  accounts: PlatformCustomerAccountsDto | null,
): string | null {
  if (!accounts || Number(accounts.company_id) !== Number(companyId)) {
    return `企业 ${companyId} 账号所属企业不一致`;
  }
  const total = Number(accounts.summary?.total);
  if (
    !Array.isArray(accounts.items) ||
    !Number.isInteger(total) ||
    total !== accounts.items.length
  ) {
    return `企业 ${companyId} 账号名单不完整：接口总数 ${accounts.summary?.total ?? '未知'}，实际 ${accounts.items?.length ?? '未知'}`;
  }
  if (accounts.items.some((account) => !/^[a-zA-Z0-9_-]+$/.test(String(account.user_id || '')))) {
    return `企业 ${companyId} 有账号缺少可推送的平台用户 ID，已取消即时发送`;
  }
  return null;
}

/** 平台跨企业发信仅以目标企业账号表为准，绝不合并当前登录企业的组织成员。 */
export function selectPlatformAccountRecipients(
  companyId: string,
  accounts: PlatformCustomerAccountsDto | null,
  allowedLevels: ReadonlySet<string> | null,
): PlatformAccountRecipient[] {
  if (!accounts || Number(accounts.company_id) !== Number(companyId)) return [];

  const seen = new Set<string>();
  const recipients: PlatformAccountRecipient[] = [];
  for (const account of accounts.items || []) {
    const permissionLevel = String(account.permission_level || '').trim();
    const adminId = String(account.user_id || '').trim();
    if (
      (!allowedLevels || allowedLevels.has(permissionLevel)) &&
      /^[a-zA-Z0-9_-]+$/.test(adminId) &&
      !seen.has(adminId)
    ) {
      seen.add(adminId);
      recipients.push({
        adminId,
        cid: companyId,
        companyName: accounts.company_name || undefined,
        displayName: account.display_name || undefined,
        permissionLevel: permissionLevel || undefined,
      });
    }
  }
  return recipients;
}

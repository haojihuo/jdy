import type { PlatformCustomerAccountsDto } from '@/service/api/platform-customers';

export type PlatformRecipientDisplayMaps = {
  personNameById: Map<string, string>;
  companyNameById: Map<string, string>;
  companiesByAdminId: Map<string, string[]>;
  /** 名册不完整时必须提示，不能把查漏误报为「未知人员」。 */
  warnings?: string[];
};

/** 发送记录 adminid 只对应平台 user_id，不得混入企业内 iam_user_id。 */
export function appendPlatformAccountsToDisplayMaps(
  maps: PlatformRecipientDisplayMaps,
  accounts: PlatformCustomerAccountsDto,
): void {
  const companyName = String(accounts.company_name || '').trim();
  if (companyName) maps.companyNameById.set(String(accounts.company_id), companyName);
  for (const item of accounts.items || []) {
    const userId = String(item.user_id || '').trim();
    if (userId) {
      const name = String(item.display_name || '').trim();
      if (name) maps.personNameById.set(userId, name);
      if (companyName) {
        const current = maps.companiesByAdminId.get(userId) || [];
        if (!current.includes(companyName)) current.push(companyName);
        maps.companiesByAdminId.set(userId, current);
      }
    }
  }
}

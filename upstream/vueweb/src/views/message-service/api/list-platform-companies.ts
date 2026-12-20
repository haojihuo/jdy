import { fetchPlatformCustomerList } from '@/service/api/platform-customers';
import {
  MAX_PLATFORM_COMPANIES,
  type PlatformCustomerCompanyRef,
  collectPlatformCompanyDirectory,
} from './platform-company-directory';

export { MAX_PLATFORM_COMPANIES };
export type { PlatformCustomerCompanyRef };

/**
 * 分页拉取平台客户企业（id + 名称）。
 * 即时全员圈人和发送记录补公司名共用，避免两套截断口径。
 */
export async function listPlatformCustomerCompanies(
  max = MAX_PLATFORM_COMPANIES,
  options: { requireComplete?: boolean } = {},
): Promise<PlatformCustomerCompanyRef[]> {
  return collectPlatformCompanyDirectory(
    fetchPlatformCustomerList,
    max,
    Boolean(options.requireComplete),
  );
}

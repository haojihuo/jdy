import {
  fetchPlatformCustomerList,
  fetchPlatformCustomerSummary,
} from '@/service/api/platform-customers';
import type { CustomerCategory, CustomerItem } from './types';

/** 获取客户分类列表（含 "全部" 项） */
export async function fetchCategories(): Promise<CustomerCategory[]> {
  const res = await fetchPlatformCustomerSummary();
  const all: CustomerCategory = {
    key: 'all',
    label: '全部客户',
    planId: null,
    count: res.total_companies,
  };
  const tabs: CustomerCategory[] = (res.tabs || []).map((t) => ({
    key: t.key,
    label: t.label,
    planId: t.plan_id,
    count: t.count,
  }));
  return [all, ...tabs.filter((t) => t.key !== 'all')];
}

export interface FetchCustomersParams {
  planId: number | null;
  keyword: string;
  page: number;
  limit: number;
}

/** 获取企业列表 */
export async function fetchCustomers(
  params: FetchCustomersParams,
): Promise<{ items: CustomerItem[]; total: number }> {
  const res = await fetchPlatformCustomerList({
    plan_id: params.planId ?? undefined,
    keyword: params.keyword || undefined,
    page: params.page,
    limit: params.limit,
  });
  const items: CustomerItem[] = (res.items || []).map((item) => ({
    companyId: item.company_id,
    companyName: item.company_name,
    planName: item.plan_name,
    certificationStatus: item.certification_status,
    adminCount: item.admin_count,
    employeeCount: item.employee_count,
  }));
  return { items, total: res.total };
}

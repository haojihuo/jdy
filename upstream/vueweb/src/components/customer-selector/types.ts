/** 客户类型分类项（来自 summary 接口 tabs） */
export interface CustomerCategory {
  key: string;
  label: string;
  planId: number | null;
  count: number;
}

/** 企业列表项（来自 customers 接口） */
export interface CustomerItem {
  companyId: number;
  companyName: string;
  planName: string | null;
  certificationStatus: string;
  adminCount: number;
  employeeCount: number;
}

/** 组件 confirm 事件返回的已选企业 */
export interface SelectedCustomer {
  id: string;
  name: string;
}

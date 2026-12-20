import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import type { CompanySubscriptionMeDto } from './company-subscription';

/**
 * 企业侧「套餐中心」：GET /api/v1/plan-center/overview（网关 overlay PlanCenterBridgeController，只读）。
 * 额度 / 功能编码与 rules-service PlanQuotaKeys、PlanFeatureKeys 一致。
 */

export const PLAN_QUOTA_KEYS = [
  'max_super_admins',
  'max_admins',
  'max_employees',
  'max_cube_systems',
  'max_records',
  'attachment_storage_mb',
  'single_file_mb',
  'data_factory_cards',
  'max_install_products',
  'ai_traffic_quota',
] as const;

export const PLAN_FEATURE_KEYS = [
  'permissionConfig',
  'formDesigner',
  'formPublish',
  'approvalFlow',
  'messagePush',
  'qrSettings',
  'productCenterAccess',
  'operationLog',
  'apiAccess',
  'dedicatedSupport',
] as const;

export type PlanQuotaKey = (typeof PLAN_QUOTA_KEYS)[number];
export type PlanFeatureKey = (typeof PLAN_FEATURE_KEYS)[number];

export interface PlanCenterPlan {
  id: number;
  code: string;
  name: string;
  description: string | null;
  charge_mode: string;
  price_type: string;
  price: number;
  discount_price: number;
  default_days: number;
  billing_cycle: string | null;
  sort_order: number;
  quotas: Record<PlanQuotaKey, number>;
  features: Record<PlanFeatureKey, boolean>;
  is_current: boolean;
}

/** 普惠智巡推送的套餐快照（契约 v1.2 §4.5 TENANT_PLAN） */
export interface PlanCenterBridgePlan {
  plan_code: string | null;
  plan_name: string | null;
  tier_level: number;
  status: 'ACTIVE' | 'EXPIRED' | 'NONE' | string;
  start_at: string | null;
  /** null = 永不过期 */
  end_at: string | null;
  /** 成员席位上限；null = 未配置 */
  seats: number | null;
  lowcode_enabled: boolean;
  snapshot_at: string | null;
}

/** 企业已绑定普惠智巡机构：套餐由对方统一售卖，津点云不再展示售卖入口 */
export interface PlanCenterBridge {
  bound: true;
  managed_by: string;
  partner_name: string | null;
  partner_no: string | null;
  locked: boolean;
  lock_reason: string | null;
  lock_message: string | null;
  /** null = 绑定了但还没收到套餐快照 */
  plan: PlanCenterBridgePlan | null;
}

export interface PlanCenterOverview {
  is_platform: boolean;
  subscription: CompanySubscriptionMeDto;
  current_plan: PlanCenterPlan | null;
  catalog: PlanCenterPlan[];
  /** null = 该项暂不统计已用量 */
  usage: Partial<Record<PlanQuotaKey, number | null>>;
  contact: string | null;
  /** 已绑定普惠智巡时有值 */
  bridge?: PlanCenterBridge | null;
}

export async function fetchPlanCenterOverview(): Promise<PlanCenterOverview> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;

  const { data } = await axios.get<PlanCenterOverview>(`${getServiceBaseURL()}/api/v1/plan-center/overview`, {
    headers,
  });
  return data;
}

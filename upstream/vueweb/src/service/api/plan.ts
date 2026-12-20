import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/** 套餐限额项（行式 KV） */
export interface PlanQuotaDto {
  id?: number;
  plan_id?: number;
  quota_key: string;
  quota_value: number;
}

/** 套餐模块开关项（行式 KV） */
export interface PlanFeatureDto {
  id?: number;
  plan_id?: number;
  feature_key: string;
  enabled: number;
  config_json?: Record<string, unknown> | null;
}

/** 后端套餐记录（GET/POST/PUT 响应） */
export interface PlanDto {
  id: number;
  code: string;
  name: string;
  plan_type: string;
  charge_mode: string;
  price_type: string;
  price: string;
  discount_price: string;
  default_days: number;
  grace_days: number;
  status: number;
  confirmed: number;
  default_plan: number;
  sort_order: number;
  description: string | null;
  extra_json: Record<string, unknown> | null;
  created_by: number | null;
  updated_by: number | null;
  created_at?: string;
  updated_at?: string;
  deleted_at?: string | null;
  quotas: PlanQuotaDto[];
  features: PlanFeatureDto[];
}

/** 创建 / 更新套餐入参（字段与后端校验一致；更新时全部可选） */
export interface PlanMutationInput {
  code?: string;
  name?: string;
  plan_type?: string;
  charge_mode?: string;
  price_type?: string;
  price?: number;
  discount_price?: number;
  default_days?: number;
  grace_days?: number;
  status?: number;
  confirmed?: number;
  default_plan?: number;
  sort_order?: number;
  description?: string | null;
  extra_json?: Record<string, unknown> | null;
  quotas?: Array<Pick<PlanQuotaDto, 'quota_key' | 'quota_value'>>;
  features?: Array<Pick<PlanFeatureDto, 'feature_key' | 'enabled' | 'config_json'>>;
}

/** 列表筛选参数 */
export interface PlanListQuery {
  status?: number;
  limit?: number;
}

function planHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function plansUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/plans${path}`;
}

/**
 * 将套餐列表响应规范为数组。
 * 兼容：裸数组、JSON 字符串、{}（空列表误编码）、{ data|items|list|plans: [] } 包装。
 */
export function normalizePlanListPayload(data: unknown): PlanDto[] {
  let payload: unknown = data;

  if (typeof payload === 'string') {
    const trimmed = payload.trim();
    if (trimmed === '') {
      return [];
    }
    try {
      payload = JSON.parse(trimmed) as unknown;
    } catch {
      throw Object.assign(
        new Error('套餐列表返回格式异常，请检查网关 ATOMIC_RULES_URL 与 rules-service 是否可用'),
        {
          response: {
            data: {
              message:
                '套餐列表返回格式异常，请检查网关 ATOMIC_RULES_URL 与 rules-service 是否可用',
            },
          },
        },
      );
    }
  }

  if (Array.isArray(payload)) {
    return payload as PlanDto[];
  }

  if (payload && typeof payload === 'object') {
    const obj = payload as Record<string, unknown>;

    // 空对象：历史网关/代理把空列表编成 {}，按无数据处理
    if (Object.keys(obj).length === 0) {
      return [];
    }

    for (const key of ['data', 'items', 'list', 'plans'] as const) {
      const nested = obj[key];
      if (Array.isArray(nested)) {
        return nested as PlanDto[];
      }
    }

    const message =
      typeof obj.message === 'string' && obj.message.trim() !== ''
        ? obj.message
        : '套餐列表返回格式异常，请检查网关 ATOMIC_RULES_URL 与 rules-service 是否可用';
    throw Object.assign(new Error(message), {
      response: { data: { message } },
    });
  }

  if (payload === null || payload === undefined) {
    return [];
  }

  throw Object.assign(
    new Error('套餐列表返回格式异常，请检查网关 ATOMIC_RULES_URL 与 rules-service 是否可用'),
    {
      response: {
        data: {
          message: '套餐列表返回格式异常，请检查网关 ATOMIC_RULES_URL 与 rules-service 是否可用',
        },
      },
    },
  );
}

/** GET /api/v1/plans — 套餐列表（含限额与开关） */
export async function fetchPlanList(query?: PlanListQuery): Promise<PlanDto[]> {
  const params: Record<string, unknown> = {};
  if (query?.status !== undefined && query?.status !== null) params.status = query.status;
  if (query?.limit) params.limit = query.limit;

  const res = await axios.get<unknown>(plansUrl(), {
    params: Object.keys(params).length ? params : undefined,
    headers: planHeaders(),
  });
  return normalizePlanListPayload(res.data);
}

/** GET /api/v1/plans/{id} — 套餐详情 */
export async function fetchPlanDetail(id: number): Promise<PlanDto> {
  const res = await axios.get<PlanDto>(plansUrl(`/${id}`), {
    headers: planHeaders(),
  });
  return res.data;
}

/** POST /api/v1/plans — 创建套餐 */
export async function createPlan(input: PlanMutationInput): Promise<PlanDto> {
  const res = await axios.post<PlanDto>(plansUrl(), input, {
    headers: planHeaders(),
  });
  return res.data;
}

/** PUT /api/v1/plans/{id} — 更新套餐 */
export async function updatePlan(id: number, input: PlanMutationInput): Promise<PlanDto> {
  const res = await axios.put<PlanDto>(plansUrl(`/${id}`), input, {
    headers: planHeaders(),
  });
  return res.data;
}

/** DELETE /api/v1/plans/{id} — 删除套餐（内置或已生效套餐返回 422） */
export async function deletePlan(id: number): Promise<{ message: string }> {
  const res = await axios.delete<{ message: string }>(plansUrl(`/${id}`), {
    headers: planHeaders(),
  });
  return res.data;
}

function readPlanErrorPayload(error: unknown) {
  return error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
}

/** 从异常中提取可展示的错误信息（优先取后端校验错误与 message） */
export function extractPlanErrorMessage(error: unknown): string {
  const err = readPlanErrorPayload(error);
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || '请求失败';
}

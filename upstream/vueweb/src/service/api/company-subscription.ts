import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

export type CompanySubscriptionStatus = 'active' | 'grace' | 'expired' | 'frozen' | string;

export interface CompanySubscriptionMeDto {
  company_id: number;
  plan_id: number | null;
  plan_code: string | null;
  plan_name: string | null;
  status: CompanySubscriptionStatus | null;
  expires_at: string | null;
  grace_ends_at: string | null;
  remaining_days: number | null;
  readonly: boolean;
  is_platform: boolean;
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

/** GET /api/v1/companies/me/subscription */
export async function fetchMyCompanySubscription(): Promise<CompanySubscriptionMeDto> {
  const { data } = await axios.get<CompanySubscriptionMeDto>(
    `${getServiceBaseURL()}/api/v1/companies/me/subscription`,
    { headers: authHeaders() },
  );
  return data;
}

export const SUBSCRIPTION_EXPIRED_CODE = 'SUBSCRIPTION_EXPIRED';

export function isSubscriptionExpiredPayload(payload: unknown): boolean {
  if (!payload || typeof payload !== 'object') return false;
  const code = (payload as { code?: unknown }).code;
  return String(code) === SUBSCRIPTION_EXPIRED_CODE;
}

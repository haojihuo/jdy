import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { type ReleaseMe, type StayFreeOver, normalizeMe, normalizeOver } from '@/components/data-release/release-model';
import { type ExportFlag, normalizeFlag } from '@/components/data-release/release-export-model';
import { getAuthorization } from '../request/shared';

/**
 * 企业侧到期状态（契约 product/67 §7），网关 /api/v1/billing/* 原样转给 billing-service。
 * GET release/me 登录即可；POST release/stay-free 只有超级管理员，超额 409 STAY_FREE_OVER_LIMIT。
 */
const BASE = '/api/v1/billing/release';

function headers() {
  const h: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

export async function fetchReleaseMe(): Promise<{ me: ReleaseMe | null; exp: ExportFlag | null }> {
  const { data } = await axios.get(`${getServiceBaseURL()}${BASE}/me`, { headers: headers(), timeout: 15 * 1000 });
  const d = (data as { data?: unknown } | null)?.data;
  return { me: normalizeMe(d), exp: normalizeFlag(d) };
}

export async function postStayFree(): Promise<void> {
  await axios.post(`${getServiceBaseURL()}${BASE}/stay-free`, {}, { headers: headers(), timeout: 60 * 1000 });
}

/** 409 超额时后端列出的最新差额；不是这种错误返回 null */
export function stayFreeOver(e: unknown): StayFreeOver[] | null {
  const d = (e as { response?: { data?: { code?: string; data?: { over?: unknown } } } })?.response?.data;
  return d?.code === 'STAY_FREE_OVER_LIMIT' ? normalizeOver(d.data?.over) : null;
}

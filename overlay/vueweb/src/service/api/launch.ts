import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { OPS_BASE, withOpsVerify } from './ops';

/**
 * 上线准备（product/32 C1）：
 *   GET    /api/v1/ops/launch                        清单（平台管理员都能看，没有密钥）
 *   PUT    /api/v1/ops/launch/{item}                 填写 {version, values}
 *   POST   /api/v1/ops/launch/{item}/test            测试并启用 {version, confirmed?}
 *   POST   /api/v1/ops/launch/BANK_TRANSFER/preview  核对用：客户会看到的完整账户
 *   POST   /api/v1/ops/launch/{item}/disable         停用
 *   POST / DELETE /api/v1/ops/launch/reviewer        审核岗加人 / 移出 {user_id}
 * 写操作只有超级管理员能做，每次都要本人的二次验证（withOpsVerify，5 分钟内不重复问）。密钥只写不读。
 */

export type LaunchItemCode = 'BANK_TRANSFER' | 'REVIEWER' | 'AGREEMENT' | 'WECHAT_PAY' | 'ALIPAY' | 'MAIL' | 'EGRESS_IP' | 'TEST_COMPANY';
export type LaunchState = 'EMPTY' | 'UNTESTED' | 'OK' | 'PROBLEM' | 'UNKNOWN';

export interface LaunchField {
  filled: boolean;
  /** 已经打过掩码，密钥类只有「已填写」 */
  text: string;
}

export interface LaunchItem {
  item: LaunchItemCode;
  state: LaunchState;
  version: number;
  fields: Record<string, LaunchField>;
  message?: string | null;
  code?: string | null;
  tested_at?: string | null;
  updated_at?: string | null;
  updated_by_name?: string | null;
  customer_visible?: boolean;
  pending_change?: boolean;
  disabled?: boolean;
  notify_url?: string | null;
  hosts?: { host: string; ok: boolean; current: boolean; seen_at: string }[];
  ips?: string[];
  members?: { user_id: number; name: string }[];
  people?: number;
  system_operator_id?: number;
  passed?: boolean;
}

export interface LaunchAdmin {
  user_id: number;
  name: string;
  super: boolean;
}

export interface LaunchOverview {
  items: LaunchItem[];
  can_edit: boolean;
  admins: LaunchAdmin[] | null;
  done: number;
  total: number;
}

async function call<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown, extra: Record<string, string> = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'Content-Type': 'application/json', ...extra };
  const auth = getAuthorization();
  if (auth) headers.Authorization = auth;
  // 测试要连外部平台、逐台核对，给足时间
  const res = await axios.request<{ data: T }>({ method, url: `${getServiceBaseURL()}${OPS_BASE}/launch${path}`, data: method === 'get' ? undefined : (body ?? {}), headers, timeout: 60 * 1000 });
  return res.data.data;
}

export const fetchLaunch = () => call<LaunchOverview>('get', '');

export const saveLaunchItem = (item: LaunchItemCode, version: number, values: Record<string, string>) =>
  withOpsVerify((h) => call<LaunchItem>('put', `/${item}`, { version, values }, h));

export const testLaunchItem = (item: LaunchItemCode, version: number, confirmed = false) =>
  withOpsVerify((h) => call<LaunchItem>('post', `/${item}/test`, confirmed ? { version, confirmed } : { version }, h));

export const disableLaunchItem = (item: LaunchItemCode, version: number) => withOpsVerify((h) => call<LaunchItem>('post', `/${item}/disable`, { version }, h));

export const previewLaunchBank = (version: number) =>
  withOpsVerify((h) => call<{ values: Record<string, string> }>('post', '/BANK_TRANSFER/preview', { version }, h));

export const changeLaunchReviewer = (action: 'add' | 'remove', userId: number) =>
  withOpsVerify((h) => call<unknown>(action === 'add' ? 'post' : 'delete', '/reviewer', { user_id: userId }, h));

export function launchErrorInfo(e: unknown): { code: string; message: string; fields: Record<string, string>; cancelled: boolean } {
  const data = (e as { response?: { data?: { code?: string; message?: string; data?: { errors?: Record<string, string> } } } })?.response?.data;
  const raw = data?.message || (e as Error)?.message || '';
  return {
    code: String(data?.code ?? ''),
    message: /[㐀-鿿]/.test(raw) ? raw : '网络不通或服务没有响应，请刷新页面看看最新状态',
    fields: data?.data?.errors ?? {},
    cancelled: !data && raw === 'cancelled',
  };
}

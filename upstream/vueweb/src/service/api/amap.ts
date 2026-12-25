import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 高德地图配置（网关 Jdy2AmapController）。安全密钥只在服务端，这里的任何接口都不会返回它。
 */

/** 网页加载地图要用的公开部分 */
export interface AmapPublicConfig {
  configured: boolean;
  key: string;
  service_path: string;
  /** 通行 Cookie 有效秒数 */
  ticket_ttl: number;
}

/** 平台管理页看到的状态 */
export interface AmapSettingsView {
  configured: boolean;
  key_set: boolean;
  key_tail: string;
  security_set: boolean;
  security_tail: string;
  security_broken: boolean;
  updated_at: string | null;
}

function headers(): Record<string, string> {
  const Authorization = getAuthorization();
  return Authorization ? { Authorization } : {};
}

/** 通行 Cookie 要和页面同一个网址才存得下、带得上，所以正式构建一律走本站，不走 VITE_API_BASE_URL */
export function amapServiceOrigin(): string {
  return import.meta.env.PROD ? window.location.origin : getServiceBaseURL();
}

export async function fetchAmapConfig(): Promise<AmapPublicConfig> {
  const res = await axios.get<{ data: AmapPublicConfig }>(`${amapServiceOrigin()}/api/v1/amap/config`, { headers: headers(), timeout: 15000 });
  return res.data.data;
}

const adminUrl = (path = '') => `${getServiceBaseURL()}/api/v1/ops/config/amap${path}`;

export async function fetchAmapSettings(): Promise<AmapSettingsView> {
  const res = await axios.get<{ data: AmapSettingsView }>(adminUrl(), { headers: headers(), timeout: 15000 });
  return res.data.data;
}

/** 留空的不传，表示不改 */
export async function saveAmapSettings(body: { key?: string; security_code?: string }): Promise<AmapSettingsView> {
  const res = await axios.post<{ data: AmapSettingsView }>(adminUrl(), body, { headers: headers(), timeout: 15000 });
  return res.data.data;
}

export async function clearAmapSettings(): Promise<AmapSettingsView> {
  const res = await axios.post<{ data: AmapSettingsView }>(adminUrl('/clear'), {}, { headers: headers(), timeout: 15000 });
  return res.data.data;
}

export async function testAmapSettings(): Promise<{ passed: boolean; message: string }> {
  const res = await axios.post<{ data: { passed: boolean; message: string } }>(adminUrl('/test'), {}, { headers: headers(), timeout: 30000 });
  return res.data.data;
}

export function amapErrorMessage(e: unknown, fallback: string): string {
  const r = (e as { response?: { data?: { message?: string } } })?.response;
  return r?.data?.message || fallback;
}

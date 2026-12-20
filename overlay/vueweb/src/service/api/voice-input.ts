import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 语音转文字（ai-service /speech/*，网关 /api/v1/ai-generator 透传）。
 *
 * 填表的人说一段话 → 浏览器切成一句一句的录音（16 kHz 单声道 WAV）→ 一句一个请求 → 服务端交给腾讯云识别。
 * 用量按录音时长记在套餐的「语音转文字」（分钟）上；额度不够时服务端回 402，默认 axios 上的 billing 拦截器会弹统一的对话框。
 * 任何登录成员可调。
 */

export interface SpeechQuota {
  /** 本月套餐里的分钟数；-1 = 不限 */
  limit: number;
  used: number;
  /** 还能用多少（套餐剩的 + 资源包剩的）；不限时为 null */
  available: number | null;
  pack_remaining: number;
  unit: string;
  unlimited: boolean;
  /** 套餐用完以后可以从余额接着用 */
  overage: boolean;
  /** 已经用完、现在一句也识别不了 */
  exhausted: boolean;
  upgrade_to: string | null;
}

export interface SpeechStatus {
  /** 平台有没有配语音识别服务 */
  configured: boolean;
  consent_required: boolean;
  /** 企业有没有授权把录音交给外部的语音识别服务 */
  consent_ok: boolean;
  /** 计费没接 / 暂时问不到时为 null */
  quota: SpeechQuota | null;
  max_seconds: number;
  min_seconds: number;
}

export interface SpeechResult {
  text: string;
  seconds: number;
  minutes: number;
  /** 这一段计没计时（没识别出文字的不计） */
  billed: boolean;
  replayed?: boolean;
}

export interface SpeechContext {
  system_key?: string;
  column_key?: string;
  field_id?: string;
  field_label?: string;
}

export interface SpeechErrorBody {
  code: string;
  message: string;
  retryable?: boolean;
  retry_after?: number;
}

function url(path: string): string {
  return `${getServiceBaseURL()}/api/v1/ai-generator/speech${path}`;
}

function headers(): Record<string, string> {
  const result: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

let statusCache: { at: number; value: SpeechStatus } | null = null;
let statusPending: Promise<SpeechStatus> | null = null;

/** 现在能不能用、本月用了多少。30 秒内重复问用上一次的（一张表单上可能有十几个开了语音输入的字段）。 */
export async function fetchSpeechStatus(force = false): Promise<SpeechStatus> {
  if (!force && statusCache && Date.now() - statusCache.at < 30_000) return statusCache.value;
  if (!statusPending) {
    statusPending = axios
      .get<{ data: SpeechStatus }>(url('/status'), { headers: headers(), timeout: 15_000 })
      .then((res) => {
        statusCache = { at: Date.now(), value: res.data.data };
        return res.data.data;
      })
      .finally(() => {
        statusPending = null;
      });
  }
  return statusPending;
}

/** 用掉了额度 / 被拒以后，下一次重新问 */
export function forgetSpeechStatus(): void {
  statusCache = null;
}

/**
 * 识别一段录音。
 * @param audioBase64 16 kHz 单声道 16 位 WAV 的 base64
 * @param key 这一段录音的号：网络抖动重发时带同一个，服务端不会重复识别、重复计时。
 *            放在请求体里（网关透传只带固定的几个请求头）。
 */
export async function recognizeSpeech(audioBase64: string, context: SpeechContext, key: string): Promise<SpeechResult> {
  const res = await axios.post<{ data: SpeechResult }>(url('/recognize'), { audio: audioBase64, key, context }, { headers: headers(), timeout: 45_000 });
  return res.data.data;
}

/** 服务端回的 {code, message}；不是这种（断网、超时、网关 5xx 没有回包）回 null */
export function resolveSpeechError(error: unknown): SpeechErrorBody | null {
  const body = axios.isAxiosError(error) ? error.response?.data : null;
  if (!body || typeof body !== 'object' || typeof (body as { code?: unknown }).code !== 'string') return null;
  const rec = body as Record<string, unknown>;
  return {
    code: String(rec.code),
    message: typeof rec.message === 'string' ? rec.message : '',
    retryable: rec.retryable === true,
    retry_after: typeof rec.retry_after === 'number' ? rec.retry_after : undefined,
  };
}

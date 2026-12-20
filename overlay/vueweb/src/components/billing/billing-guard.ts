import { createApp } from 'vue';
import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';

/**
 * 全局「额度不足 / 功能未开通 / 余额不足」拦截（契约 D7、§5.1）。
 *
 * 任何接口（网关、ai-service、page-service……原样透传 billing 的错误）返回下面这几个码，都弹同一个对话框，
 * 直接给「升级套餐 / 购买资源包 / 充值」，跳费用中心对应标签（plan-center?tab=…）。
 *
 * 接在三处（overlay/patches.d/75-billing-enterprise.mjs）：
 *   1. service/request/index.ts 的 onError 最前面：命中就弹框并 return —— 不再跳 /exception/403、500，也不再 toast；
 *   2. 默认 axios 实例的响应拦截器（上游 30 多个接口文件用裸 axios）：只弹框，错误照常抛给调用方；
 *   3. service/api/ai-quota.ts 的 handleQuotaError：AI 页面原来就靠它决定「已处理、别再 toast」，
 *      这里让它也认 billing 的码（同一个错误对象只弹一次）。
 *
 * 不拦 /api/v1/billing/*：费用中心自己的请求（余额不足、没开通渠道）就地提示，不在收银台上再叠一个对话框。
 * 同一时间只开一个对话框；并发请求一起被拒时不会叠一摞。
 */

export const BILLING_DIALOG_CODES = [
  'QUOTA_EXCEEDED',
  'INSUFFICIENT_BALANCE',
  'FEATURE_NOT_IN_PLAN',
  'CONCURRENCY_LIMIT',
  'BILLING_UNAVAILABLE',
] as const;

export type BillingDialogCode = (typeof BILLING_DIALOG_CODES)[number];

export interface BillingDialogPayload {
  code: BillingDialogCode;
  message: string;
  data: Record<string, unknown>;
}

/** 额度被拒 / 变化后广播，费用中心、AI 额度角标据此刷新 */
export const BILLING_CHANGED = 'billing:changed';

function asRecord(v: unknown): Record<string, unknown> | null {
  return v && typeof v === 'object' ? (v as Record<string, unknown>) : null;
}

function fromBody(body: unknown): BillingDialogPayload | null {
  const rec = asRecord(body);
  if (!rec) return null;
  const code = rec.code;
  if (typeof code !== 'string' || !(BILLING_DIALOG_CODES as readonly string[]).includes(code)) return null;
  return {
    code: code as BillingDialogCode,
    message: typeof rec.message === 'string' ? rec.message : '',
    data: asRecord(rec.data) ?? {},
  };
}

/** axios 错误 / fetch 解析出的回包 / 带 code 的 Error → billing 弹框信息；不是则 null */
export function resolveBillingError(error: unknown): BillingDialogPayload | null {
  if (axios.isAxiosError(error)) return fromBody(error.response?.data);
  const rec = asRecord(error);
  if (!rec) return null;
  // 有的调用方把整个回包挂在 response.data / body 上
  return fromBody(rec) ?? fromBody(asRecord(rec.response)?.data) ?? fromBody(rec.body);
}

function isBillingApiUrl(error: unknown): boolean {
  if (!axios.isAxiosError(error)) return false;
  const url = `${error.config?.baseURL ?? ''}${error.config?.url ?? ''}`;
  return url.includes('/api/v1/billing/');
}

const handled = new WeakSet<object>();
let open = false;

/**
 * 认出 billing 的码就弹统一对话框，返回 true（调用方不要再 toast）；不认得返回 false。
 * 费用中心自己的接口（/api/v1/billing/*）返回 false，交给页面就地处理。
 */
export function handleBillingError(error: unknown): boolean {
  if (isBillingApiUrl(error)) return false;
  const payload = resolveBillingError(error);
  if (!payload) return false;
  if (error && typeof error === 'object') {
    if (handled.has(error)) return true;
    handled.add(error);
  }
  if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent(BILLING_CHANGED, { detail: payload }));
  if (open) return true;
  open = true;
  try {
    showDialog(payload);
  } catch {
    open = false;
  }
  return true;
}

/**
 * 对话框组件按需加载：本文件被 service/request/index.ts 在启动时引入，静态引入对话框会把 router、billing 接口
 * 一起拉进请求层的初始化链（它们本身又依赖请求层），容易形成循环依赖；按需加载也不占首屏体积。
 */
function showDialog(payload: BillingDialogPayload) {
  import('./billing-quota-dialog.vue')
    .then(({ default: BillingQuotaDialog }) => {
      const host = document.createElement('div');
      document.body.appendChild(host);
      const app = createApp(BillingQuotaDialog, {
        payload,
        onClosed: () => {
          app.unmount();
          host.remove();
          open = false;
        },
      });
      app.mount(host);
    })
    .catch(() => {
      open = false;
    });
}

function isGatewayApi(error: unknown): boolean {
  if (!axios.isAxiosError(error)) return false;
  const raw = error.config?.url || '';
  if (!raw) return false;
  try {
    const origin = window.location.origin;
    const target = new URL(raw, new URL(error.config?.baseURL || origin, origin));
    const gateway = new URL(getServiceBaseURL() || origin, origin);
    return target.origin === gateway.origin && target.pathname.startsWith('/api/v1/');
  } catch {
    return false;
  }
}

let installed = false;

/** 默认 axios 实例：只弹框，不吞错误（调用方原有的 catch 逻辑照常走） */
export function installBillingAxiosGuard(): void {
  if (installed) return;
  installed = true;
  axios.interceptors.response.use(
    (response) => response,
    (error) => {
      if (isGatewayApi(error)) handleBillingError(error);
      return Promise.reject(error);
    },
  );
}

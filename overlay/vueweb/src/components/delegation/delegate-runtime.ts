import axios from 'axios';
import type { AxiosInstance, CreateAxiosDefaults } from 'axios';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { WatermarkProps } from 'element-plus';
import { clearDelegateSession, isDelegateMode, readDelegateSession } from './delegate-session';

/**
 * 委托模式的运行时行为（F 包）。由 patches.d/78-partner-delegation-fe.mjs 接进上游：
 *   - service/request/shared.ts handleHttpUnauthorized：委托标签页收到 401 → endDelegateSession，不走上游的 resetStore（那会清登录态、跳登录页）；
 *   - store/modules/auth/index.ts logout：委托模式下「退出登录」= 退出委托；
 *   - App.vue：装 423 提示拦截器、全屏水印内容。
 * 不 import router / store：shared.ts 被很多地方引用，这里引 router 会造成循环依赖；跳转一律用 location.replace 整页刷新，
 * 刷新后所有 store 按新的存储状态重新初始化，不会残留客户企业的数据。
 */

function routerBase(): string {
  const base = (import.meta.env.VITE_BASE_URL as string | undefined) || '/';
  return base.endsWith('/') ? base : `${base}/`;
}

/** 委托结束后落脚的页面（delegate-enter 的「已结束」状态，不会再自动换 token） */
export function delegateEndedUrl(reason: string): string {
  return `${routerBase()}delegate-enter?ended=${encodeURIComponent(reason)}`;
}

let ending = false;

/**
 * 结束本标签页的委托会话：只清 sessionStorage，localStorage 里伙伴本人的登录态不动。
 * reason：expired（token 到期 / 被收回 → 401）、exit（主动退出）
 */
export function endDelegateSession(reason: 'expired' | 'exit' | string = 'expired'): void {
  if (ending) return;
  ending = true;
  clearDelegateSession();
  window.location.replace(delegateEndedUrl(reason));
}

/** 主动退出委托：先让后端吊销委托 token，再清本地，最后尝试关掉标签页（脚本打开的标签页才能关） */
export async function exitDelegation(confirm = true): Promise<void> {
  if (!isDelegateMode()) return;
  if (confirm) {
    try {
      await ElMessageBox.confirm('退出后本标签页的委托会话立即失效，需要时可在委托工作台重新进入。', '退出委托', {
        confirmButtonText: '退出委托',
        cancelButtonText: '取消',
        type: 'warning',
      });
    } catch {
      return;
    }
  }
  try {
    // 动态引入：本文件被 request/shared.ts 引用，静态引接口文件会形成循环依赖
    const { exitDelegateSession } = await import('@/service/api/partner-delegation');
    await exitDelegateSession();
  } catch {
    // token 已失效 / 网络失败：本地照样清；服务端 token 最长 8 小时、空闲 30 分钟自然失效
  }
  clearDelegateSession();
  try {
    window.close();
  } catch {
    // 不是脚本打开的标签页关不掉
  }
  // window.close 不生效时（用户手动打开的地址）落到「已结束」页
  window.setTimeout(() => window.location.replace(delegateEndedUrl('exit')), 300);
}

/** 委托 401 的统一处理（patch 进 handleHttpUnauthorized 开头）；返回 true 表示已处理，上游逻辑不要再执行 */
export function handleDelegateUnauthorized(): boolean {
  if (!isDelegateMode()) return false;
  endDelegateSession('expired');
  return true;
}

let installed = false;
let lockTipOpen = false;

function lockPayload(error: unknown): { delegation_id?: number; delegation_no?: string; system_ids?: number[] } | null {
  if (!axios.isAxiosError(error) || error.response?.status !== 423) return null;
  const body = error.response.data as { code?: unknown; data?: Record<string, any> } | undefined;
  if (!body || body.code !== 'DESIGN_LOCKED_BY_DELEGATION') return null;
  return body.data ?? {};
}

let lastTip = { key: '', at: 0 };

/** 同一提示 3 秒内只弹一次（一个页面常常并发好几个请求一起被拒） */
function tipOnce(key: string, show: () => void): void {
  const now = Date.now();
  if (lastTip.key === key && now - lastTip.at < 3000) return;
  lastTip = { key, at: now };
  show();
}

/**
 * W4：网关第二批（W2）在委托会话下新加的三种拒绝，统一给中文提示（只在委托标签页里；错误照样往下抛，调用方原有处理不变）：
 *  - 503 DELEGATION_AUDIT_UNAVAILABLE：审计落盘不可用，委托请求一律拒绝（fail-closed）；
 *  - 503 DELEGATION_COLUMN_TYPE_UNAVAILABLE：查不到栏目类型，无法判断能否提交；
 *  - 403 DELEGATION_ROUTE_FORBIDDEN 且是表单实例提交：流程表单提交会启动审批，委托身份不能提交，只能存草稿由企业成员提交。
 */
function delegationRejectTip(error: unknown): void {
  if (!isDelegateMode() || !axios.isAxiosError(error) || !error.response) return;
  const status = error.response.status;
  const body = error.response.data as { code?: unknown; message?: unknown } | undefined;
  const code = typeof body?.code === 'string' ? body.code : '';
  if (status === 503 && code === 'DELEGATION_AUDIT_UNAVAILABLE') {
    tipOnce(code, () => ElMessage.error({ message: '委托操作暂时无法留痕，平台已暂停委托身份的操作，请稍后重试（这不影响企业员工正常使用）。', duration: 6000 }));
  } else if (status === 503 && code === 'DELEGATION_COLUMN_TYPE_UNAVAILABLE') {
    tipOnce(code, () => ElMessage.warning({ message: '暂时无法确认这个栏目能否由委托身份提交，请稍后重试；也可以先存草稿。', duration: 6000 }));
  } else if (status === 403 && code === 'DELEGATION_ROUTE_FORBIDDEN' && /forms\/instances/.test(String(error.config?.url ?? ''))) {
    tipOnce(code, () =>
      ElMessageBox.alert(
        '这是流程表单，提交会启动审批，委托身份不能提交。请改用「存草稿」保存，再请企业成员打开草稿提交。本次提交没有生效。',
        '不能以委托身份提交流程表单',
        { type: 'warning', confirmButtonText: '知道了' },
      ).catch(() => undefined),
    );
  }
}

function onLockError(error: unknown): Promise<never> {
  delegationRejectTip(error);
  const lock = lockPayload(error);
  if (lock && !lockTipOpen) {
    lockTipOpen = true;
    const no = lock.delegation_no || (lock.delegation_id ? `#${lock.delegation_id}` : '');
    ElMessageBox.alert(
      `该系统正在由服务商委托修改${no ? `（委托单 ${no}）` : ''}，委托期间只能录入数据，不能修改表单、栏目、审批、打印等结构。` +
        '如确需修改，请联系企业超级管理员在「服务商 · 委托与验收」中处理。',
      '系统设计已锁定',
      { type: 'warning', confirmButtonText: '知道了' },
    )
      .catch(() => undefined)
      .finally(() => {
        lockTipOpen = false;
      });
  }
  return Promise.reject(error);
}

const GUARDED = Symbol.for('jdy2.delegation.lockGuard');

/** 给一个 axios 实例装 423 提示（幂等） */
export function guardAxiosInstance(inst: AxiosInstance): AxiosInstance {
  const tagged = inst as AxiosInstance & { [GUARDED]?: boolean };
  if (tagged[GUARDED]) return inst;
  tagged[GUARDED] = true;
  inst.interceptors.response.use((response) => response, onLockError);
  return inst;
}

let createWrapped = false;

/**
 * W4（F §5 第 22 条）：上游绝大多数请求走 axios.create 出来的实例（@sa/axios 的 createFlatRequest、authorizedHttp、
 * 数据工厂 http、crontab…），只装默认实例收不到 423。这里把 axios.create 包一层：之后建的每个实例都自动装上提示。
 * delegate-boot.ts 是 main.ts 的第一个 import，它一加载就调用这里，早于任何模块级的 axios.create。
 */
export function wrapAxiosCreate(): void {
  if (createWrapped) return;
  createWrapped = true;
  const original = axios.create.bind(axios);
  axios.create = ((config?: CreateAxiosDefaults) => guardAxiosInstance(original(config))) as typeof axios.create;
}

/**
 * 设计锁（契约 §2：423 DESIGN_LOCKED_BY_DELEGATION）的统一提示。只认这一个码，其他错误原样往下传。
 * 默认实例 + 所有 axios.create 实例（见 wrapAxiosCreate）。
 */
export function installDelegationAxiosGuard(): void {
  wrapAxiosCreate();
  if (installed) return;
  installed = true;
  guardAxiosInstance(axios);
}

/**
 * 委托模式的全屏水印（覆盖主题里的水印设置）：伙伴名 + 员工名 + 手机尾号 + 日期时间（分钟）。
 * 非委托模式返回 null，App.vue 继续用原来的水印配置。
 */
export function delegateWatermarkProps(now: Date = new Date()): WatermarkProps | null {
  const s = readDelegateSession();
  if (!s) return null;
  const i = s.info;
  const pad = (n: number) => String(n).padStart(2, '0');
  const stamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}`;
  const who = [i.partner_name, i.user_display, i.mobile_tail ? `尾号${i.mobile_tail}` : ''].filter(Boolean).join(' · ');
  return {
    content: [who || '服务商委托', stamp],
    cross: true,
    fontSize: 14,
    lineHeight: 18,
    gap: [120, 120],
    rotate: -18,
    zIndex: 9999,
    font: { color: i.mode === 'production' ? 'rgba(220, 38, 38, 0.13)' : 'rgba(234, 88, 12, 0.13)' },
  } as WatermarkProps;
}

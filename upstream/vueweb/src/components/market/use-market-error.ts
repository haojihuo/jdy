import { createApp } from 'vue';
import axios from 'axios';
import { ElMessage, ElMessageBox } from 'element-plus';
import { BILLING_DIALOG_CODES, type BillingDialogPayload, handleBillingError, resolveBillingError } from '@/components/billing/billing-guard';
import { formatCents } from '@/components/billing/billing-format';
import { FEATURE_NAMES, LISTING_REASONS, PRICING_CODES } from '@/components/market-seller/seller-dict';
import { partnerErrorText } from '@/components/partner/use-partner-error';
import { MarketApiError } from '@/service/api/market';
import { getServiceBaseURL } from '@/utils/service';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';

/**
 * 应用市场错误的统一处理（契约 §2 错误码、§8「useMarketError 统一弹窗」、MG.md「MF1」节）。
 *
 *   弹窗：APP_LICENSE_READONLY / APP_LICENSE_SUSPENDED（去续费，data.renew_url）、MARKET_MANAGED_LOCKED、SEAT_LIMIT、
 *         INSTALL_PRECHECK_FAILED（逐项列出；额度项交给已上线的「额度不足」对话框）、ALREADY_OWNED（去安装）
 *   额度类（QUOTA_EXCEEDED、FEATURE_NOT_IN_PLAN……）：交给 billing-guard 的「额度不足」对话框，不在这里重复弹
 *   其余（FEATURE_DISABLED、STAFF_FORBIDDEN、DELEGATE_FORBIDDEN、STATE_CONFLICT、LISTING_*、定价阻断码……）：中文 toast
 *
 * 用法：
 *   const { handleMarketError, marketErrorText } = useMarketError();
 *   try { ... } catch (e) { handleMarketError(e, '提交失败'); }
 * handleMarketError 总会给用户一个反馈；返回 true 表示是认得的业务码（已弹窗）。
 *
 * MKI 集成：企业端（MF1 useMarketError）与卖家侧（MF2 useSellerError）合并为本文件一份实现。
 *   - 文案按 scope 区分：'buyer'（默认，企业端）/ 'seller'（伙伴端、平台端），只有少数码（STAFF_FORBIDDEN 等）措辞不同；
 *   - 卖家侧的上架闸门 / 定价阻断码用 ElMessageBox 弹窗，结算码（MH）给中文 toast；
 *   - components/market-seller/use-seller-error.ts 只剩别名（handleSellerError = handleMarketError(…, {scope:'seller'})），老页面 import 不用改。
 *   - market-partner.ts / market-admin.ts 复用 market.ts 的 MarketApiError，instanceof 只认一个类。
 *
 * 另有 installMarketAxiosGuard()：运行时闸门的码出现在表单、审批、AI 工具等非市场页面上，由 MarketLicenseBanner 挂载时装一次全局拦截器，
 * 命中就弹同一个对话框（只弹，不吞错误；市场自己的 /api/v1/market/* 请求由页面处理，拦截器不管，避免一错两弹）。
 */

export type MarketErrorScope = 'buyer' | 'seller';

export interface MarketErrorPayload {
  code: string;
  message: string;
  data: Record<string, any>;
  status?: number;
}

export interface MarketDialogView {
  tone: 'warn' | 'bad' | 'info';
  icon?: 'lock' | 'warn';
  title: string;
  text: string;
  sub?: string;
  items: { msg: string; level: string; fix_url?: string | null; billing?: BillingDialogPayload | null }[];
  actions: { label: string; primary?: boolean; to?: string | { name: string; query?: Record<string, string> } }[];
}

export const MARKET_DIALOG_CODES = [
  'APP_LICENSE_READONLY',
  'APP_LICENSE_SUSPENDED',
  'MARKET_MANAGED_LOCKED',
  'SEAT_LIMIT',
  'INSTALL_PRECHECK_FAILED',
  'ALREADY_OWNED',
] as const;

function asRecord(v: unknown): Record<string, any> | null {
  return v && typeof v === 'object' ? (v as Record<string, any>) : null;
}

/** MarketApiError / axios 错误 / 回包对象 → {code, message, data}；认不出返回 null */
export function resolveMarketError(error: unknown): MarketErrorPayload | null {
  if (error instanceof MarketApiError) {
    return { code: error.code, message: error.message, data: asRecord(error.data) ?? {}, status: error.status };
  }
  let body: Record<string, any> | null = null;
  let status: number | undefined;
  if (axios.isAxiosError(error)) {
    body = asRecord(error.response?.data);
    status = error.response?.status;
    // 接口没部署 / 路由不存在时网关回 404 HTML 或空体：归一成 NOT_READY，页面显示「准备中」而不是报错
    if ((!body || typeof body.code !== 'string') && status === 404) return { code: 'NOT_READY', message: '', data: {}, status };
  } else {
    const rec = asRecord(error);
    body = rec && typeof rec.code === 'string' ? rec : asRecord(asRecord(rec?.response)?.data);
  }
  if (!body || typeof body.code !== 'string') return null;
  return { code: body.code, message: typeof body.message === 'string' ? body.message : '', data: asRecord(body.data) ?? {}, status };
}

const CJK = /[㐀-鿿]/;

/** 开关名（FEATURE_DISABLED.data.feature）与定价 / 上架码文案统一取 seller-dict，企业端与卖家侧只维护一份 */
export function featureName(feature?: string | null): string {
  return FEATURE_NAMES[String(feature ?? '')] ?? '该功能';
}

/** 开关关闭（FEATURE_DISABLED）或接口未就绪（404 / NOT_READY / NOT_SUPPORTED）——页面据此显示占位而不是报错 */
export function isFeatureOff(error: unknown): { off: boolean; feature?: string; notReady?: boolean } {
  const p = resolveMarketError(error);
  if (!p) return { off: false };
  if (p.code === 'FEATURE_DISABLED') return { off: true, feature: String(p.data.feature ?? '') };
  if (p.code === 'NOT_READY') return { off: true, notReady: true };
  return { off: false };
}

/** 契约 §2 的码 → 中文文案（弹窗类的码也给一句话，供就地显示） */
export function marketErrorText(error: unknown, fallback = '操作失败，请稍后重试', scope: MarketErrorScope = 'buyer'): string {
  const p = resolveMarketError(error);
  if (!p) return jdy2ErrorMessage(error, fallback);
  const d = p.data;
  const serverText = p.message && CJK.test(p.message) ? p.message : '';
  const seller = scope === 'seller';
  if (PRICING_CODES[p.code] && p.code !== 'LISTING_QUOTA_EXCEEDED' && p.code !== 'DEPOSIT_SHORTFALL') {
    const allowed = asRecord(d.allowed);
    const extra =
      allowed && Array.isArray(allowed.price_range_cents)
        ? `（允许 ${formatCents(allowed.price_range_cents[0])} ~ ${formatCents(allowed.price_range_cents[1])}）`
        : '';
    return serverText || `${PRICING_CODES[p.code]}${extra}`;
  }
  switch (p.code) {
    case 'NOT_READY':
      return '该功能的后端接口还在联调中，请稍后再试';
    case 'NOT_SUPPORTED':
      return serverText || '暂不支持这项操作';
    case 'FEATURE_DISABLED':
      return `「${featureName(d.feature)}」暂未开放`;
    case 'DELEGATE_FORBIDDEN':
      return '委托会话不能访问应用市场（不能代客户购买、安装或退款），请用本企业账号操作';
    case 'PLATFORM_ONLY':
      return '只有平台管理员可以执行此操作';
    case 'NOT_A_PARTNER':
    case 'PARTNER_NOT_FOUND':
      return '当前企业还不是合作伙伴，不能使用卖家功能';
    case 'FINANCE_FORBIDDEN':
      return '没有财务权限：结算单确认、开票、转预存款需要企业财务或伙伴财务';
    case 'STAFF_FORBIDDEN':
      if (serverText) return serverText;
      return seller
        ? '你在伙伴团队里的角色不能做这项操作（作品运营 / 伙伴财务 / 管理员分工见「团队成员」）'
        : '你在本企业没有这项操作的权限：下单、续费和售后需要财务权限，安装需要超管或该系统的设计权限';
    case 'PRODUCT_NOT_FOUND':
      return '商品不存在或已下架';
    case 'LICENSE_NOT_FOUND':
      return '授权不存在';
    case 'ORDER_NOT_FOUND':
      return '订单不存在';
    case 'APP_LICENSE_READONLY':
      return '该应用的授权已到期，目前只读：可以查看和导出，不能新增、修改或发起审批';
    case 'APP_LICENSE_SUSPENDED':
      return '该应用的授权已停用，续费后恢复';
    case 'MARKET_MANAGED_LOCKED':
      return '这是「平台持续更新」的市场应用，结构由服务商维护，不能直接修改';
    case 'MARKET_TOOL_COPY_FORBIDDEN':
      return '市场购买的 AI 小工具不能导出或复制';
    case 'SEAT_LIMIT':
      return `席位已满（已分配 ${d.assigned ?? '—'} / 共 ${d.seats ?? '—'}），请先加席位或调整人员`;
    case 'INSTALL_IN_PROGRESS':
      return '已有安装任务正在进行，请等它结束后再操作';
    case 'INSTALL_PRECHECK_FAILED': {
      const items = Array.isArray(d.items) ? d.items : [];
      const first = items.find((i: any) => i?.level === 'error') ?? items[0];
      return first?.msg ? `安装预检没通过：${first.msg}` : '安装预检没通过';
    }
    case 'ALREADY_OWNED':
      return '你已拥有该应用的有效授权，可以直接去安装';
    case 'PRICE_CHANGED':
      return '价格或校验结果有变化，请确认后重新提交';
    case 'SERVICE_STANDALONE_DISABLED':
      return '服务商品暂时只能随软服一体组合购买';
    case 'STATE_CONFLICT': {
      const allowed = Array.isArray(d.allowed) ? d.allowed.join('、') : '';
      if (serverText) return serverText;
      return d.state ? `当前状态「${d.state}」不允许此操作${allowed ? `（可在 ${allowed} 时操作）` : ''}` : '当前状态不允许这个操作，请刷新后再试';
    }
    case 'AFTERSALE_NOT_ALLOWED':
      return serverText || '这笔订单当前不能申请这类售后';
    case 'DUPLICATE':
      return serverText || '重复提交：该操作已经处理过，请刷新后查看';
    case 'DUAL_REVIEW_REQUIRED':
      return serverText && !/同一个人/.test(serverText) ? serverText : '这项操作需要双人审核：发起人和审核人不能是同一个人，请换一位平台管理员审批';
    case 'UPSTREAM_UNAVAILABLE':
      if (serverText && !serverText.startsWith('依赖的服务')) return serverText; // 后端给了具体说明（如「订单还没有取消」「支付单还在确认」）
      return d.service ? `相关服务（${d.service}）暂时不可用，请稍后再试` : '依赖的服务暂时不可用，请稍后重试';
    case 'VALIDATION_FAILED': {
      const errs = asRecord(d.errors);
      const first = errs ? Object.values(errs).flat()[0] : null;
      return typeof first === 'string' && first ? first : serverText || '提交的内容有误，请检查后重试';
    }
    case 'LISTING_FORBIDDEN':
      return LISTING_REASONS[String(d.reason ?? '')] ?? (serverText || '当前不能上架');
    case 'LISTING_QUOTA_EXCEEDED':
      return `上架名额已用完（${d.used ?? '—'} / ${d.limit ?? '—'}），升级伙伴套餐或下架归档旧商品可释放名额`;
    case 'DEPOSIT_SHORTFALL':
      return LISTING_REASONS.DEPOSIT_SHORTFALL;
    case 'PACKAGE_INVALID':
      return '包校验未通过，请打开扫描报告按提示修改后重新打包';
    case 'RULE_CONFLICT':
      return serverText || '同一层有作用域完全相同、优先级也相同的规则，请调整作用域或优先级';
    // —— 结算（billing MH）——
    case 'INVOICE_AMOUNT_MISMATCH':
      return '发票金额必须等于本单「需开票金额」';
    case 'OFFSET_EXCEEDS_PAYABLE':
      return '抵销金额超过本单剩余应付';
    case 'WALLET_NOT_ALLOWED':
      return '只能转入预存款或保证金钱包';
    case 'BANK_SERIAL_REQUIRED':
      return '付款审批必须录入银行流水号';
    case 'DEPOSIT_FIRST':
      return '还有保证金可扣：请先发起扣保证金，再出应付平台款';
    case 'REVERSAL_EXCEEDS_SETTLED':
      return '冲回金额超过可冲回额';
    case 'USE_MARKET_REFUND':
      return '市场订单请在「市场售后」里退款';
    default:
      if (serverText) return serverText;
      return seller ? partnerErrorText(error, fallback) : jdy2ErrorMessage(error, fallback);
  }
}

function billingPayloadOf(item: Record<string, any>): BillingDialogPayload | null {
  const data = asRecord(item.data);
  if (!data) return null;
  // 配额项内嵌 billing 的 402 data：可能带 code，也可能只有 {meter, limit, used}
  const code = typeof data.code === 'string' && (BILLING_DIALOG_CODES as readonly string[]).includes(data.code) ? data.code : 'QUOTA_EXCEEDED';
  return { code: code as BillingDialogPayload['code'], message: String(item.msg ?? ''), data: asRecord(data.data) ?? data };
}

/** 认得的码 → 对话框内容；不需要弹窗返回 null */
export function marketDialogView(p: MarketErrorPayload): MarketDialogView | null {
  const d = p.data;
  switch (p.code) {
    case 'APP_LICENSE_READONLY':
    case 'APP_LICENSE_SUSPENDED': {
      const renew = typeof d.renew_url === 'string' && d.renew_url.startsWith('/') ? d.renew_url : d.license_id ? `/app-market/my-apps?license=${d.license_id}` : '/app-market/my-apps';
      const readonly = p.code === 'APP_LICENSE_READONLY';
      return {
        tone: readonly ? 'warn' : 'bad',
        icon: 'lock',
        title: readonly ? '应用授权已到期（只读）' : '应用授权已停用',
        text: readonly
          ? '该应用的订阅已到期，目前处于只读：数据可以查看和导出，新增、修改和发起审批已暂停。续费后立即恢复。'
          : '该应用的订阅已停用，成员暂时不能使用。数据仍然保留，管理员可以导出；续费后立即恢复。',
        sub: '续费需要财务权限；没有权限请联系企业超管或财务管理员。',
        items: [],
        actions: [{ label: '去续费', primary: true, to: renew }],
      };
    }
    case 'MARKET_MANAGED_LOCKED':
      return {
        tone: 'info',
        icon: 'lock',
        title: '「平台持续更新」的应用不能修改结构',
        text: '这是从应用市场安装的「平台持续更新」应用，表单、审批和打印的结构由服务商统一维护和升级，企业内不能直接修改。',
        sub: '需要改动请联系服务商；买断（一次性安装）的应用装好后可以自由修改。',
        items: [],
        actions: [{ label: '查看我的应用', to: '/app-market/my-apps' }],
      };
    case 'SEAT_LIMIT':
      return {
        tone: 'warn',
        title: '席位已满',
        text: `这个应用按席位授权，已分配 ${d.assigned ?? '—'} 人 / 共 ${d.seats ?? '—'} 个席位（超管不占席位）。请先加席位，或减少可访问的成员。`,
        items: [],
        actions: [{ label: '去加席位', primary: true, to: d.license_id ? `/app-market/my-apps?license=${d.license_id}` : '/app-market/my-apps' }],
      };
    case 'INSTALL_PRECHECK_FAILED': {
      const items = (Array.isArray(d.items) ? d.items : []).map((i: Record<string, any>) => {
        const isQuota = String(i.key ?? '').startsWith('quota');
        return {
          msg: String(i.msg ?? i.key ?? ''),
          level: String(i.level ?? 'error'),
          fix_url: isQuota ? null : (i.fix_url ?? null),
          billing: isQuota ? billingPayloadOf(i) : null,
        };
      });
      return {
        tone: 'warn',
        title: '还不能安装',
        text: d.usage?.advice ? `下面这些检查没有通过。${d.usage.advice}` : '下面这些检查没有通过，处理后再试：',
        items,
        actions: [],
      };
    }
    case 'ALREADY_OWNED':
      return {
        tone: 'info',
        title: '你已拥有这个应用',
        text: '本企业已有有效授权，不用重复购买。买断的应用同时只能有 1 个在用实例，可以换装到别的系统。',
        items: [],
        actions: [{ label: '去安装', primary: true, to: d.license_id ? `/app-market/install?license=${d.license_id}` : '/app-market/my-apps' }],
      };
    default:
      return null;
  }
}

let open = false;

function showDialog(view: MarketDialogView) {
  if (open) return;
  open = true;
  import('./market-error-dialog.vue')
    .then(({ default: MarketErrorDialog }) => {
      const host = document.createElement('div');
      document.body.appendChild(host);
      const app = createApp(MarketErrorDialog, {
        view,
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

const handled = new WeakSet<object>();

/** 是认得的弹窗码就弹窗并返回 true；否则返回 false（不提示） */
export function showMarketDialog(error: unknown): boolean {
  const p = resolveMarketError(error);
  if (!p) return false;
  const view = marketDialogView(p);
  if (!view) return false;
  if (error && typeof error === 'object') {
    if (handled.has(error)) return true;
    handled.add(error);
  }
  showDialog(view);
  return true;
}

/** 卖家侧弹窗码：上架闸门、定价阻断（PRICE_NEEDS_REVIEW / FAR_FROM_SUGGESTED 只是提示，不弹） */
const SELLER_DIALOG_CODES = ['LISTING_FORBIDDEN', 'LISTING_QUOTA_EXCEEDED', 'DEPOSIT_SHORTFALL', 'PACKAGE_INVALID', ...Object.keys(PRICING_CODES)].filter(
  (c) => c !== 'PRICE_NEEDS_REVIEW' && c !== 'FAR_FROM_SUGGESTED',
);

function showSellerDialog(error: unknown, p: MarketErrorPayload, fallback: string): boolean {
  if (!SELLER_DIALOG_CODES.includes(p.code)) return false;
  if (error && typeof error === 'object') {
    if (handled.has(error)) return true;
    handled.add(error);
  }
  const title = p.code.startsWith('LISTING') || p.code === 'DEPOSIT_SHORTFALL' || p.code === 'PACKAGE_INVALID' ? '暂时不能上架' : '价格未通过校验';
  const trace =
    Array.isArray(p.data.trace) && p.data.trace.length
      ? `\n\n规则来源：${p.data.trace.map((t: any) => `${t.field} ← ${t.rule ?? t.layer ?? ''}`).slice(0, 3).join('；')}`
      : '';
  ElMessageBox.alert(`${marketErrorText(error, fallback, 'seller')}${trace}`, title, { confirmButtonText: '知道了', type: 'warning' }).catch(() => {});
  return true;
}

export interface MarketErrorOptions {
  /** 不 toast（加载失败时页面自己显示占位）；弹窗类的码照样弹 */
  silent?: boolean;
  scope?: MarketErrorScope;
}

/**
 * 统一处理：额度码 → billing「额度不足」对话框；运行时 / 安装码 → 市场对话框；上架闸门 / 定价阻断 → 说明弹窗；其余 toast。
 * 返回 true 表示已弹窗（认得的业务码）。第三个参数兼容老写法（只传 {silent}）。
 */
export function handleMarketError(error: unknown, fallback = '操作失败，请稍后重试', options: MarketErrorOptions = {}): boolean {
  if (resolveBillingError(error) && handleBillingError(error)) return true;
  if (showMarketDialog(error)) return true;
  const p = resolveMarketError(error);
  if (p && showSellerDialog(error, p, fallback)) return true;
  if (!options.silent) ElMessage.error(marketErrorText(error, fallback, options.scope ?? 'buyer'));
  return false;
}

/** 双人操作发起成功后的统一提示 */
export function toastDualPending(what = '操作') {
  ElMessage.success(`${what}已发起，等待另一位平台管理员审批后生效`);
}

export function useMarketError() {
  return { handleMarketError, marketErrorText, resolveMarketError, showMarketDialog, isFeatureOff, featureName, toastDualPending };
}

// ---------------- 全局拦截：非市场页面上的运行时闸门 ----------------

const GATE_CODES = ['APP_LICENSE_READONLY', 'APP_LICENSE_SUSPENDED', 'MARKET_MANAGED_LOCKED', 'SEAT_LIMIT', 'MARKET_TOOL_COPY_FORBIDDEN'];

function isGatewayNonMarket(error: unknown): boolean {
  if (!axios.isAxiosError(error)) return false;
  const raw = error.config?.url || '';
  if (!raw) return false;
  try {
    const origin = window.location.origin;
    const target = new URL(raw, new URL(error.config?.baseURL || origin, origin));
    const gateway = new URL(getServiceBaseURL() || origin, origin);
    return target.origin === gateway.origin && target.pathname.startsWith('/api/v1/') && !target.pathname.startsWith('/api/v1/market/');
  } catch {
    return false;
  }
}

let installed = false;

export function installMarketAxiosGuard(): void {
  if (installed) return;
  installed = true;
  axios.interceptors.response.use(
    (response) => response,
    (error) => {
      if (isGatewayNonMarket(error)) {
        const p = resolveMarketError(error);
        if (p && GATE_CODES.includes(p.code)) {
          if (p.code === 'MARKET_TOOL_COPY_FORBIDDEN') ElMessage.warning(marketErrorText(error));
          else showMarketDialog(error);
          if (typeof window !== 'undefined') window.dispatchEvent(new CustomEvent('market:license-blocked', { detail: p }));
        }
      }
      return Promise.reject(error);
    },
  );
}

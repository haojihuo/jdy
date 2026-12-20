import { createApp } from 'vue';
import axios from 'axios';
import { ElMessage } from 'element-plus';
import { handleBillingError, resolveBillingError } from '@/components/billing/billing-guard';
import { PartnerApiError } from '@/service/api/partner-core';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { capabilityName, holdFlagMeta, membershipStatusMeta } from './partner-dict';

/**
 * 合作伙伴接口错误的统一处理（契约 §2 错误码 + §8「错误码由 usePartnerError 统一弹窗」）。
 *
 *   ELIGIBILITY_NOT_MET     弹窗逐条列出门槛差距（要求 / 实际 / 是否通过 / 去完成）
 *   PARTNER_QUOTA_EXCEEDED  弹窗显示权益名、上限、已用，给「升级伙伴套餐」入口（跳 partner-center_memberships）
 *   CAPABILITY_DENIED       弹窗说明缺哪项能力、被哪些限制标记拦住
 *   billing 的码（QUOTA_EXCEEDED 等原样透传）交给已上线的「额度不足」对话框（billing-guard），不在这里再弹
 *   其余码（STATE_CONFLICT、STAFF_FORBIDDEN、DUAL_REVIEW_REQUIRED……）出一条中文 toast
 *
 * 用法（各包页面）：
 *   const { handlePartnerError, partnerErrorText } = usePartnerError();
 *   try { await xxx(); } catch (e) { handlePartnerError(e, '提交失败'); }
 * handlePartnerError 总会给用户一个反馈（弹窗或 toast），返回 true 表示是认得的业务码（已弹窗），调用方不需要再提示。
 * 只想要文案（比如表单下方就地显示）用 partnerErrorText(e)。
 */

export const PARTNER_DIALOG_CODES = ['ELIGIBILITY_NOT_MET', 'PARTNER_QUOTA_EXCEEDED', 'CAPABILITY_DENIED'] as const;
export type PartnerDialogCode = (typeof PARTNER_DIALOG_CODES)[number];

export interface PartnerErrorPayload {
  code: string;
  message: string;
  data: Record<string, any>;
  status?: number;
}

function asRecord(v: unknown): Record<string, any> | null {
  return v && typeof v === 'object' ? (v as Record<string, any>) : null;
}

/** PartnerApiError / axios 错误 / 回包对象 → {code, message, data}；认不出返回 null */
export function resolvePartnerError(error: unknown): PartnerErrorPayload | null {
  if (error instanceof PartnerApiError) {
    return { code: error.code, message: error.message, data: asRecord(error.data) ?? {}, status: error.status };
  }
  let body: Record<string, any> | null = null;
  let status: number | undefined;
  if (axios.isAxiosError(error)) {
    body = asRecord(error.response?.data);
    status = error.response?.status;
  } else {
    const rec = asRecord(error);
    body = rec && typeof rec.code === 'string' ? rec : asRecord(asRecord(rec?.response)?.data);
  }
  if (!body || typeof body.code !== 'string') return null;
  return { code: body.code, message: typeof body.message === 'string' ? body.message : '', data: asRecord(body.data) ?? {}, status };
}

const CJK = /[㐀-鿿]/;

/** 契约 §2 的码 → 中文文案（弹窗类的码也给一句话，供就地显示） */
export function partnerErrorText(error: unknown, fallback = '操作失败，请稍后重试'): string {
  const p = resolvePartnerError(error);
  if (!p) return jdy2ErrorMessage(error, fallback);
  const d = p.data;
  const serverText = p.message && CJK.test(p.message) ? p.message : '';
  switch (p.code) {
    case 'PARTNER_NOT_FOUND':
      return '当前企业还不是合作伙伴，或该身份不存在';
    case 'CAPABILITY_DENIED': {
      const flags = Array.isArray(d.flags) ? d.flags.map((f: string) => holdFlagMeta(f).label).join('、') : '';
      if (flags) return `该身份目前受限（${flags}），暂时不能进行此操作`;
      return `该身份没有「${capabilityName(String(d.capability ?? ''))}」能力`;
    }
    case 'STAFF_FORBIDDEN':
      return '你在本企业没有处理伙伴事务的权限，请联系企业超管在「合作伙伴中心 · 团队分工」里分配';
    case 'PLATFORM_ONLY':
      return '只有平台管理员可以执行此操作';
    case 'PARTNER_QUOTA_EXCEEDED':
      return `「${d.name ?? d.key ?? '伙伴权益'}」已达上限（${d.used ?? '—'} / ${d.limit ?? '—'}），升级伙伴套餐可提高上限`;
    case 'STATE_CONFLICT': {
      const st = d.state ? membershipStatusMeta(String(d.state)).label : '';
      return serverText || (st ? `当前状态「${st}」不允许此操作` : '当前状态不允许此操作，请刷新后重试');
    }
    case 'ELIGIBILITY_NOT_MET': {
      const failed = Array.isArray(d.items) ? d.items.filter((i: any) => !i.passed).length : 0;
      return failed ? `还有 ${failed} 项门槛条件未满足` : '门槛条件未满足';
    }
    case 'DUPLICATE':
      return serverText || '重复提交：该操作已经处理过，请刷新后查看';
    case 'VALIDATION_FAILED': {
      const errors = asRecord(d.errors);
      const first = errors ? Object.values(errors).flat()[0] : null;
      return typeof first === 'string' && first ? first : serverText || '填写的内容有误，请检查后再提交';
    }
    case 'DUAL_REVIEW_REQUIRED':
      // 后端给了具体原因（例如系统操作账号不能复核资金操作）时用后端的
      return serverText && serverText !== '发起人和审核人不能是同一个人'
        ? serverText
        : '这项操作需要双人审核：发起人和审核人不能是同一个人，请换一位平台管理员审核';
    case 'REVIEWER_NOT_IN_POST':
    case 'REVIEW_POST_UNDERSTAFFED':
      return serverText || '资金类操作的发起人和复核人都必须在资金审核岗，请先在「伙伴流程 → 审核岗」里配置成员';
    case 'DESIGN_LOCKED_BY_DELEGATION':
      return '委托进行中，相关系统的设计已锁定（只能录数据，不能改结构）';
    case 'FEATURE_DISABLED':
      return d.feature === 'sandbox' ? '搭建类委托（沙箱）暂未开放' : '委托功能暂未开放';
    case 'UPSTREAM_UNAVAILABLE':
      return '相关服务暂时不可用，请稍后再试';
    default:
      return serverText || jdy2ErrorMessage(error, fallback);
  }
}

let dialogOpen = false;
const handled = new WeakSet<object>();

function showDialog(payload: PartnerErrorPayload) {
  if (dialogOpen || typeof document === 'undefined') return;
  dialogOpen = true;
  // 按需加载：本文件会被很多页面引入，对话框体积不进首屏；单独 app 挂到 body，跳转用 router 单例
  import('./partner-error-dialog.vue')
    .then(({ default: Dialog }) => {
      const host = document.createElement('div');
      document.body.appendChild(host);
      const app = createApp(Dialog, {
        payload,
        onClosed: () => {
          app.unmount();
          host.remove();
          dialogOpen = false;
        },
      });
      app.mount(host);
    })
    .catch(() => {
      dialogOpen = false;
      ElMessage.error(partnerErrorText(payload));
    });
}

/**
 * 统一处理：弹窗类的码弹窗、billing 的码交给额度不足对话框、其余 toast。
 * 返回 true = 认得的业务码已弹窗（调用方别再提示）；false = 已 toast 兜底文案。
 * silent = true 时只做弹窗类，不 toast（调用方自己就地显示文案）。
 */
export function handlePartnerError(error: unknown, fallback?: string, options?: { silent?: boolean }): boolean {
  // billing 码：全局 axios 拦截器多半已经弹过（同一错误对象只弹一次），这里再调一次保证 fetch / 自定义错误也能弹
  // （/api/v1/billing/* 自己的请求 billing-guard 不弹，落到下面 toast）
  if (resolveBillingError(error) && handleBillingError(error)) return true;
  const p = resolvePartnerError(error);
  if (p && (PARTNER_DIALOG_CODES as readonly string[]).includes(p.code)) {
    if (error && typeof error === 'object') {
      if (handled.has(error)) return true;
      handled.add(error);
    }
    showDialog(p);
    return true;
  }
  if (!options?.silent) ElMessage.error(partnerErrorText(error, fallback));
  return false;
}

export function usePartnerError() {
  return { handlePartnerError, partnerErrorText, resolvePartnerError };
}

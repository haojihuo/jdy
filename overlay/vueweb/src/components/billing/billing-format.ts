import axios from 'axios';
import { ElMessage } from 'element-plus';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { BillingApiError } from '@/service/api/billing';

/**
 * 费用中心的公共口径：版本、计量项名称与单位、金额（分）格式化、状态文案、错误文案。
 * 计量项目录照抄契约 §3（概览接口没带名称时用这里兜底）；AI 一律叫「算力点」（契约 D1）。
 */

export const EDITION_ORDER = ['FREE', 'BASIC', 'PRO', 'FLAGSHIP'] as const;

export const EDITION_META: Record<string, { name: string; rank: number; tagline: string }> = {
  FREE: { name: '免费版', rank: 0, tagline: '小团队起步，体验核心搭建能力' },
  BASIC: { name: '基础版', rank: 1, tagline: '部门级应用，解锁数据工厂、单据生成与消息推送' },
  PRO: { name: '专业版', rank: 2, tagline: '企业级规模，在线文档、余额续用，AI 额度更充足' },
  FLAGSHIP: { name: '旗舰版', rank: 3, tagline: '集团级容量，多数用量不限' },
  INTERNAL: { name: '内部无限版', rank: 9, tagline: '平台指派，全部不限、长期有效' },
};

export function editionName(code: string | null | undefined, fallback?: string | null): string {
  if (fallback) return fallback;
  return EDITION_META[String(code ?? '')]?.name ?? (code ? String(code) : '—');
}

export function editionRank(code: string | null | undefined): number {
  return EDITION_META[String(code ?? '')]?.rank ?? -1;
}

export interface MeterMeta {
  name: string;
  type: Api.Billing.MeterType;
  unit: string;
  /** 有对应资源包可买 */
  pack?: boolean;
}

/** 契约 §3 目录（key 不可改） */
export const METER_META: Record<string, MeterMeta> = {
  ai_points: { name: '算力点', type: 'FLOW', unit: '点', pack: true },
  points: { name: '点数', type: 'FLOW', unit: '点', pack: true }, // FXQ：统一点数（billing 冻结被拒时 data.meter = points）
  page_assist_runs: { name: '页面助手运行', type: 'FLOW', unit: '次', pack: true },
  screenshots: { name: '截图', type: 'FLOW', unit: '张' },
  page_builds: { name: '页面编译 / 发布', type: 'FLOW', unit: '次' },
  ai_vision_images: { name: 'AI 看图', type: 'FLOW', unit: '张' },
  ocr_calls: { name: '文字识别', type: 'FLOW', unit: '次' },
  asr_minutes: { name: '语音转文字', type: 'FLOW', unit: '分钟', pack: true },
  ai_concurrent_runs: { name: '同时运行的 AI 生成任务', type: 'RATE', unit: '个' },
  ai_run_max_points: { name: '单次 AI 任务最多消耗', type: 'CAP', unit: '点' },
  max_employees: { name: '成员', type: 'STOCK', unit: '人', pack: true },
  max_admins: { name: '管理员', type: 'STOCK', unit: '人' },
  max_super_admins: { name: '超级管理员', type: 'STOCK', unit: '人' },
  max_cube_systems: { name: '系统', type: 'STOCK', unit: '个', pack: true },
  max_custom_pages: { name: '自定义页面', type: 'STOCK', unit: '个' },
  max_forms_per_system: { name: '单系统表单数', type: 'CAP', unit: '个' },
  max_records: { name: '记录数', type: 'STOCK', unit: '条', pack: true },
  storage_mb: { name: '存储', type: 'STOCK', unit: 'MB', pack: true },
  single_file_mb: { name: '单文件大小', type: 'CAP', unit: 'MB' },
  data_factory_cards: { name: '数据工厂卡片', type: 'STOCK', unit: '个' },
  max_docgen_rules: { name: '自动生成规则', type: 'STOCK', unit: '条' },
  max_reports: { name: '报表', type: 'STOCK', unit: '张' },
  df_runs: { name: '数据工厂运行', type: 'FLOW', unit: '次' },
  df_min_schedule_minutes: { name: '定时最短间隔', type: 'CAP', unit: '分钟' },
  docgen_docs: { name: '单据生成', type: 'FLOW', unit: '份' },
  max_surveys: { name: '问卷', type: 'STOCK', unit: '份' },
  survey_responses: { name: '问卷答卷', type: 'FLOW', unit: '份' },
  sms: { name: '短信', type: 'FLOW', unit: '条', pack: true },
  wps_sessions: { name: '在线文档打开', type: 'FLOW', unit: '次' },
  wps_concurrency: { name: '在线文档同时编辑', type: 'RATE', unit: '个' },
  crontab_tasks: { name: '定时消息任务', type: 'STOCK', unit: '个' },
  messages: { name: '消息推送', type: 'FLOW', unit: '条' },
  api_calls: { name: '开放 API 调用', type: 'FLOW', unit: '次' },
  form_import_rows: { name: '表单导入行数', type: 'FLOW', unit: '行' }, // 低代码第四波 Z1
  form_export_max_rows: { name: '单次导出最多行数', type: 'CAP', unit: '行' }, // 低代码第四波 Z1
};

/** 用量页的分组（顺序即展示顺序）；api_calls 契约说一期只预留，不展示 */
export const METER_GROUPS: { title: string; desc: string; keys: string[] }[] = [
  {
    title: 'AI 与页面',
    desc: '按自然月统计，每月 1 日重置；资源包额度不清零',
    keys: ['ai_points', 'page_assist_runs', 'ai_vision_images', 'ocr_calls', 'asr_minutes', 'screenshots', 'page_builds'],
  },
  {
    title: '人员与搭建',
    desc: '当前存量 / 上限',
    keys: ['max_employees', 'max_admins', 'max_super_admins', 'max_cube_systems', 'max_custom_pages', 'data_factory_cards', 'max_docgen_rules', 'max_reports', 'max_surveys', 'crontab_tasks'],
  },
  { title: '数据与存储', desc: '当前存量 / 上限', keys: ['max_records', 'storage_mb'] },
  {
    title: '运行与消息',
    desc: '按自然月统计，每月 1 日重置',
    keys: ['df_runs', 'docgen_docs', 'survey_responses', 'sms', 'messages', 'wps_sessions'],
  },
  {
    title: '单次与并发上限',
    desc: '每次操作或同一时刻的上限，不累计',
    keys: ['ai_concurrent_runs', 'ai_run_max_points', 'single_file_mb', 'max_forms_per_system', 'df_min_schedule_minutes', 'wps_concurrency'],
  },
  // 低代码第四波 Z1：表单 Excel 导入导出
  { title: '表单导入导出', desc: '导入行数按自然月统计（新增 + 更新），每月 1 日重置；导出为单次上限', keys: ['form_import_rows', 'form_export_max_rows'] },
];

export const FEATURE_NAMES: Record<string, string> = {
  f_ai_studio: 'AI 生成系统',
  f_ai_insight: 'AI 问数',
  f_ai_tools: 'AI 小工具',
  f_custom_page: '自定义页面',
  f_page_assist: '页面助手',
  f_data_factory: '数据工厂',
  f_docgen: '单据生成',
  f_docgen_custom: '自建生成规则',
  f_df_external: '外部数据源（连数据库、传文件）',
  f_weboffice: '在线文档',
  f_survey: '问卷',
  f_message_push: '消息推送',
  f_print_designer: '打印模板设计',
  f_form_import: '表单 Excel 导入', // 低代码第四波 Z1
  f_form_export: '表单 Excel 导出', // 低代码第四波 Z1
  f_overage: '余额续用',
};

export function meterMeta(key: string, from?: { name?: string; unit?: string; type?: Api.Billing.MeterType }): MeterMeta {
  const base = METER_META[key] ?? { name: key, type: 'FLOW' as const, unit: '' };
  return {
    ...base,
    name: from?.name || base.name,
    unit: from?.unit || base.unit,
    type: from?.type || base.type,
  };
}

/** 单位显示：AI 的「点」对用户统一叫「算力点」 */
export function unitText(key: string, unit?: string): string {
  const u = unit || METER_META[key]?.unit || '';
  if (key === 'ai_points' || key === 'ai_run_max_points') return '算力点';
  return u;
}

export function isUnlimited(v: number | null | undefined): boolean {
  return typeof v === 'number' && v < 0;
}

/** 计量数值：-1 = 不限；MB ≥ 1024 显示 GB */
export function formatQty(key: string, v: number | null | undefined, unit?: string): string {
  if (v === null || v === undefined || !Number.isFinite(v)) return '—';
  if (v < 0) return '不限';
  const u = unitText(key, unit);
  if (u === 'MB' && v >= 1024) {
    const gb = v / 1024;
    return `${Number.isInteger(gb) ? gb : gb.toFixed(1)} GB`;
  }
  return `${formatNum(v)} ${u}`.trim();
}

/** 只要数字（不带单位） */
export function formatNum(v: number | null | undefined): string {
  if (v === null || v === undefined || !Number.isFinite(v)) return '—';
  if (v < 0) return '不限';
  return (Math.round(v * 100) / 100).toLocaleString('zh-CN');
}

/** 分 → 「¥1,234.50」 */
export function formatCents(cents: number | null | undefined, options?: { sign?: boolean }): string {
  if (cents === null || cents === undefined || !Number.isFinite(cents)) return '—';
  const abs = Math.abs(cents) / 100;
  const text = `¥${abs.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  if (cents < 0) return `-${text}`;
  return options?.sign && cents > 0 ? `+${text}` : text;
}

/** 分 → 「1,234.50」（大字排版用） */
export function centsNumber(cents: number | null | undefined): string {
  if (cents === null || cents === undefined || !Number.isFinite(cents)) return '—';
  return (cents / 100).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/** 元（输入框）→ 分；四舍五入到分 */
export function yuanToCents(yuan: number | null | undefined): number {
  if (yuan === null || yuan === undefined || !Number.isFinite(yuan)) return 0;
  return Math.round(yuan * 100);
}

export function usagePercent(used: number | null | undefined, limit: number | null | undefined): number {
  if (used === null || used === undefined || limit === null || limit === undefined) return 0;
  if (limit < 0) return 0;
  if (limit === 0) return used > 0 ? 100 : 0;
  return Math.min(100, Math.round((used / limit) * 100));
}

export function toneOf(percent: number): 'ok' | 'warn' | 'bad' {
  if (percent >= 100) return 'bad';
  if (percent >= 80) return 'warn';
  return 'ok';
}

export function formatDate(v: string | null | undefined): string {
  const t = v?.trim() ?? '';
  if (!t) return '—';
  return t.match(/^(\d{4}-\d{2}-\d{2})/)?.[1] ?? t;
}

export function formatDateTime(v: string | null | undefined): string {
  const t = v?.trim() ?? '';
  if (!t) return '—';
  return t.match(/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2})/)?.[1]?.replace('T', ' ') ?? t;
}

export function remainingDays(v: string | null | undefined): number | null {
  if (!v) return null;
  const ts = Date.parse(v.replace(' ', 'T'));
  return Number.isFinite(ts) ? Math.max(0, Math.ceil((ts - Date.now()) / 86_400_000)) : null;
}

type Tone = 'success' | 'warning' | 'danger' | 'info' | 'primary';

export const SUB_STATUS: Record<string, { label: string; tone: Tone }> = {
  ACTIVE: { label: '服务中', tone: 'success' },
  TRIAL: { label: '试用中', tone: 'primary' },
  GRACE: { label: '宽限期', tone: 'warning' },
  EXPIRED: { label: '已到期', tone: 'danger' },
  FROZEN: { label: '已冻结', tone: 'danger' },
};

export function subStatus(s: string | null | undefined) {
  return SUB_STATUS[String(s ?? '').toUpperCase()] ?? { label: s ? String(s) : '未知', tone: 'info' as Tone };
}

export const ORDER_STATUS: Record<string, { label: string; tone: Tone }> = {
  PENDING: { label: '待支付', tone: 'warning' },
  PAID: { label: '已支付', tone: 'success' },
  FULFILLED: { label: '已生效', tone: 'success' },
  CANCELLED: { label: '已取消', tone: 'info' },
  CLOSED: { label: '已关闭', tone: 'info' },
  REFUNDING: { label: '退款中', tone: 'warning' },
  REFUNDED: { label: '已退款', tone: 'info' },
  PARTIAL_REFUNDED: { label: '部分退款', tone: 'info' },
};

export const ORDER_TYPE: Record<string, string> = {
  NEW: '开通',
  RENEW: '续费',
  UPGRADE: '升级',
  DOWNGRADE: '降级',
  PACK: '资源包',
  TRIAL: '试用',
};

export const RECHARGE_STATUS: Record<string, { label: string; tone: Tone }> = {
  PENDING: { label: '待转账', tone: 'warning' },
  REVIEWING: { label: '审核中', tone: 'primary' },
  SUCCESS: { label: '已到账', tone: 'success' },
  REJECTED: { label: '已驳回', tone: 'danger' },
  CLOSED: { label: '已关闭', tone: 'info' },
};

export const CHANNEL_NAMES: Record<string, string> = {
  BALANCE: '余额支付',
  BANK_TRANSFER: '对公转账',
  WECHAT_PAY: '微信支付',
  ALIPAY: '支付宝',
  HUIFU: '扫码支付',
  ADMIN_CREDIT: '平台入账',
};

export function statusOf<T extends { label: string; tone: Tone }>(map: Record<string, T>, s: string | null | undefined) {
  return map[String(s ?? '').toUpperCase()] ?? { label: s ? String(s) : '—', tone: 'info' as Tone };
}

export const CYCLE_NAMES: Record<string, string> = { MONTH: '月付', YEAR: '年付' };

/** 取出 billing 错误码（axios 错误的回包 / BillingApiError） */
export function billingErrorCode(error: unknown): string {
  if (error instanceof BillingApiError) return error.code;
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { code?: unknown } | undefined;
    return typeof data?.code === 'string' ? data.code : '';
  }
  return '';
}

export function billingErrorData<T = Record<string, unknown>>(error: unknown): T | null {
  if (error instanceof BillingApiError) return (error.data ?? null) as T | null;
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { data?: unknown } | undefined;
    return (data?.data ?? null) as T | null;
  }
  return null;
}

/** 费用中心里的错误文案：认契约 §5.1 的码，其余交给全站统一的 jdy2ErrorMessage */
export function billingErrorText(error: unknown, fallback = '操作失败，请稍后重试'): string {
  const code = billingErrorCode(error);
  const data = billingErrorData<Record<string, unknown>>(error) ?? {};
  switch (code) {
    case 'FINANCE_FORBIDDEN':
      return '没有财务权限：请联系企业超级管理员办理，或请超管在「设置」里把你加为财务管理员';
    case 'CHANNEL_NOT_ENABLED':
      return `${CHANNEL_NAMES[String(data.channel ?? '')] ?? '这种付款方式'}现在不能用，请换一种付款方式`;
    case 'INSUFFICIENT_BALANCE':
      return `余额不足：还需 ${formatCents(Number(data.need_cents ?? 0))}，当前可用 ${formatCents(Number(data.balance_cents ?? 0))}`;
    case 'BILLING_UNAVAILABLE':
      return '计费服务暂时不可用，请稍后再试';
    default:
      break;
  }
  if (error instanceof BillingApiError) return error.message && /[㐀-鿿]/.test(error.message) ? error.message : fallback;
  return jdy2ErrorMessage(error, fallback);
}

export function toastBillingError(error: unknown, fallback?: string) {
  ElMessage.error(billingErrorText(error, fallback));
}

/** 支付方式卡片（billing-pay-methods.vue） */
export interface PayMethodOption {
  code: string;
  name: string;
  desc: string;
  enabled: boolean;
  /** 右侧补充（比如余额支付显示可用余额） */
  extra?: string;
}

export { NO_CHANNEL_TEXT, resolveChannels } from './billing-channels';
export type { ChannelOption } from './billing-channels';

import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';
import { type SiteConfig, unwrapWebsite, websiteApi } from './website';

/**
 * 企业官网 S4：AI 起稿与改写（site-service routes/site-ai.php，网关 /api/v1/website/ai/* 原样转发）。
 *
 *   GET  /website/ai/options       向导选项：行业、栏目、风格、主题、价格（起稿 30 点 / 改写 2 点 / SEO 2 点）、模型是否就绪
 *   POST /website/ai/drafts        开始起稿 → 202 {id, status: running, steps}；前端每 2 秒 GET /drafts/{id} 直到 done / failed
 *   GET  /website/ai/drafts/{id}   进度与结果：plans[3] = {key, name, theme, summary, source: ai|fallback, config}
 *   POST /website/ai/rewrite       区块文案改写 {type, props, mode, instruction?, context?} → {props, changed, points}
 *   POST /website/ai/seo           SEO 生成 {config, page?, context?} → {seo: {title, keywords, description}, points}
 *
 * 选定方案：站点已开通 → PUT /website/site/config（S1，带 revision）；没开通 → POST /website/site {config}（S1 §8）。
 * 回包 {code, message, data}；错误 402 QUOTA_EXCEEDED（点数不够）、409 SITE_AI_BUSY、422 SITE_AI_REFERENCE_REJECTED / SITE_AI_INVALID_INPUT、
 * 503 SITE_AI_DISABLED。失败（含退回行业默认方案）不扣点。
 */

export interface AiOption {
  key: string;
  label: string;
}

export interface AiIndustryOption {
  key: string;
  name: string;
  default_columns: string[];
  style: string;
}

export interface AiThemeOption {
  key: string;
  name: string;
  primary: string;
  accent: string;
}

export interface AiOptions {
  enabled: boolean;
  model_ready: boolean;
  industries: AiIndustryOption[];
  columns: AiOption[];
  styles: AiOption[];
  rewrite_modes: AiOption[];
  themes: AiThemeOption[];
  points: { draft: number; rewrite: number; seo: number };
  reference_enabled: boolean;
}

export interface AiDraftInput {
  company: string;
  industry: string;
  business?: string;
  city?: string;
  phone?: string;
  address?: string;
  email?: string;
  style?: string;
  columns?: string[];
  reference_url?: string;
  /** 素材引用：asset:<id>（先经 S1 素材接口上传） */
  assets?: { kind: 'logo' | 'photo'; url: string }[];
  /** 第几次生成（「换一批」+1） */
  round?: number;
}

export type AiStepState = 'wait' | 'run' | 'done' | 'skip' | 'fail';

export interface AiDraftStep {
  key: string;
  label: string;
  state: AiStepState;
  note?: string;
}

export interface AiDraftPlan {
  key: string;
  name: string;
  theme: string;
  summary: string;
  source: 'ai' | 'fallback';
  config: SiteConfig;
}

export interface AiDraftSummary {
  nav: string[];
  pages: number;
  home_sections: number;
  chars: number;
  seo: boolean;
}

export interface AiDraftState {
  id: string;
  status: 'running' | 'done' | 'failed';
  steps: AiDraftStep[];
  source?: 'ai' | 'mixed' | 'fallback';
  plans?: AiDraftPlan[];
  summary?: AiDraftSummary;
  warnings?: string[];
  charged_points?: number;
  reference?: { columns: string[]; sections: string[] } | null;
  error?: string;
}

export interface AiSeoResult {
  seo: { title: string; keywords: string; description: string };
  points: number;
}

function aiUrl(path: string): string {
  return `${getServiceBaseURL()}/api/v1/website/ai${path}`;
}

function headers(json = true): Record<string, string> {
  const h: Record<string, string> = { Accept: 'application/json' };
  if (json) h['Content-Type'] = 'application/json';
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

export async function fetchAiOptions(): Promise<AiOptions> {
  const { data } = await axios.get(aiUrl('/options'), { headers: headers(false), timeout: 15_000 });
  return unwrapWebsite<AiOptions>(data);
}

export async function startAiDraft(input: AiDraftInput): Promise<AiDraftState> {
  const { data } = await axios.post(aiUrl('/drafts'), input, { headers: headers(), timeout: 60_000 });
  return unwrapWebsite<AiDraftState>(data);
}

export async function fetchAiDraft(id: string): Promise<AiDraftState> {
  const { data } = await axios.get(aiUrl(`/drafts/${encodeURIComponent(id)}`), { headers: headers(false), timeout: 15_000 });
  return unwrapWebsite<AiDraftState>(data);
}

export async function aiGenerateSeo(config: SiteConfig, page?: string, context?: { company?: string; city?: string; business?: string }): Promise<AiSeoResult> {
  const { data } = await axios.post(aiUrl('/seo'), { config, page, context }, { headers: headers(), timeout: 90_000 });
  return unwrapWebsite<AiSeoResult>(data);
}

/**
 * 上传向导素材（logo / 现场照片）。S1 的素材挂在站点上：还没开通时先开通一个空站点（一家一站，之后选定方案会整份覆盖配置）。
 * 回 asset:<id>。
 */
export async function uploadWizardAsset(file: File): Promise<string> {
  const api = await websiteApi();
  const bundle = await api.getSite();
  if (!bundle) {
    await axios.post(`${getServiceBaseURL()}/api/v1/website/site`, {}, { headers: headers(), timeout: 30_000 });
  }
  const asset = await api.uploadAsset(file);
  return `asset:${asset.id}`;
}

/**
 * 选定方案：已开通 → 整份替换草稿配置（但保留 AI 不碰的站点设置：页头页脚、统计代码、留言表单绑定、备案号、专属样式）；
 * 没开通 → 带配置开通。
 */
export async function applyAiPlan(config: SiteConfig): Promise<void> {
  const api = await websiteApi();
  const bundle = await api.getSite();
  if (bundle) {
    const old = bundle.config;
    const merged: SiteConfig = {
      ...config,
      header: old.header ?? config.header ?? null,
      footer: old.footer ?? config.footer ?? null,
      analytics: old.analytics ?? null,
      lead_form: old.lead_form ?? null,
      info: { ...old.info, ...config.info, icp: old.info?.icp || '', police: old.info?.police || '', wechat_qr: old.info?.wechat_qr || '' },
    };
    if (old.custom_css) merged.custom_css = old.custom_css;
    await api.saveConfig(merged, bundle.site.revision);
    return;
  }
  await axios.post(`${getServiceBaseURL()}/api/v1/website/site`, { config }, { headers: headers(), timeout: 30_000 });
}

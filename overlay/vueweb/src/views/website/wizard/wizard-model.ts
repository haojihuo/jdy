import type { AiDraftInput } from '@/service/api/website-ai';
import type { SiteConfig } from '@/service/api/website';

/**
 * 企业官网 S4：向导的纯函数（表单 → 起稿入参、方案缩略图模型）。不碰 DOM、不发请求。
 */

export interface WizardForm {
  company: string;
  industry: string;
  business: string;
  city: string;
  phone: string;
  address: string;
  email: string;
  style: string;
  columns: string[];
  referenceUrl: string;
}

export function emptyWizardForm(): WizardForm {
  return { company: '', industry: '', business: '', city: '', phone: '', address: '', email: '', style: 'steady', columns: [], referenceUrl: '' };
}

/** 前端先挡一遍明显不对的输入（服务端照样校验）；回第一条问题，没有回空串 */
export function wizardProblem(f: WizardForm): string {
  if (!f.company.trim()) return '请填写公司名称';
  if (f.company.trim().length > 40) return '公司名称最多 40 个字';
  if (!f.industry) return '请选择行业';
  if (f.business.length > 500) return '主营业务最多 500 个字';
  if (f.phone && !/^[0-9+\-() ]{3,30}$/.test(f.phone.trim())) return '电话只能填数字、空格和 + - ( )';
  if (f.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.email.trim())) return '邮箱格式不对';
  const ref = f.referenceUrl.trim();
  if (ref && !/^https?:\/\/[^\s/]+/i.test(ref)) return '参考网址要以 http:// 或 https:// 开头';
  return '';
}

export function toDraftInput(f: WizardForm, assets: { kind: 'logo' | 'photo'; url: string }[], round: number): AiDraftInput {
  const s = (v: string) => v.trim();
  const input: AiDraftInput = { company: s(f.company), industry: f.industry, style: f.style, columns: [...f.columns], round };
  if (s(f.business)) input.business = s(f.business);
  if (s(f.city)) input.city = s(f.city);
  if (s(f.phone)) input.phone = s(f.phone);
  if (s(f.address)) input.address = s(f.address);
  if (s(f.email)) input.email = s(f.email);
  if (s(f.referenceUrl)) input.reference_url = s(f.referenceUrl);
  if (assets.length) input.assets = assets;
  return input;
}

// ---------------------------------------------------------------------------------------------- 缩略图

export interface ThumbPalette {
  bg: string;
  bg2: string;
  text: string;
  text2: string;
  primary: string;
  accent: string;
  radius: string;
  serif: boolean;
}

/** 三套主题的底色（外观照原型 product/website-design/prototype.html；主色辅色以配置为准） */
const THEME_BASE: Record<string, Omit<ThumbPalette, 'primary' | 'accent'>> = {
  'steady-blue': { bg: '#ffffff', bg2: '#f4f7fb', text: '#1f2329', text2: '#5b6472', radius: '4px', serif: true },
  'tech-dark': { bg: '#0f1b2d', bg2: '#13243b', text: '#e8eef7', text2: '#9fb0c6', radius: '10px', serif: false },
  'clean-white': { bg: '#ffffff', bg2: '#f6f6f4', text: '#222222', text2: '#6b6b6b', radius: '0', serif: true },
};

export function thumbPalette(config: Pick<SiteConfig, 'theme' | 'brand'>): ThumbPalette {
  const base = THEME_BASE[config.theme] || THEME_BASE['steady-blue'];
  const color = (v: unknown, d: string) => (typeof v === 'string' && /^#[0-9a-f]{3,6}$/i.test(v) ? v : d);
  return { ...base, primary: color(config.brand?.primary, '#1F5FBF'), accent: color(config.brand?.accent, '#F29B30') };
}

export type ThumbKind = 'hero' | 'stats' | 'grid' | 'media' | 'cards' | 'table' | 'band' | 'form' | 'timeline' | 'generic';

export interface ThumbBlock {
  id: string;
  type: string;
  kind: ThumbKind;
  title: string;
  subtitle: string;
  items: string[];
}

const KIND: Record<string, ThumbKind> = {
  hero: 'hero',
  page_banner: 'hero',
  stats: 'stats',
  service_grid: 'grid',
  text_image: 'media',
  intro: 'media',
  case_wall: 'cards',
  news_list: 'cards',
  certificates: 'cards',
  partners: 'cards',
  team: 'cards',
  disclosure: 'table',
  jobs: 'table',
  downloads: 'table',
  cta: 'band',
  lead_form: 'form',
  contact: 'form',
  timeline: 'timeline',
};

function txt(v: unknown, max = 40): string {
  return typeof v === 'string' ? v.replace(/<[^>]*>/g, '').trim().slice(0, max) : '';
}

/** 首页可见区块 → 缩略图块（只取标题、几项名称；文字都走 Vue 插值，天然转义） */
export function thumbBlocks(config: Pick<SiteConfig, 'pages'>, pageKey = 'home'): ThumbBlock[] {
  const page = (config.pages || []).find((p) => p.key === pageKey) || (config.pages || [])[0];
  if (!page) return [];
  return (page.sections || [])
    .filter((s) => s.visible !== false)
    .map((s) => {
      const p = (s.props || {}) as Record<string, unknown>;
      const slides = Array.isArray(p.slides) ? (p.slides as Record<string, unknown>[]) : [];
      const list = Array.isArray(p.items) ? (p.items as Record<string, unknown>[]) : Array.isArray(p.nodes) ? (p.nodes as Record<string, unknown>[]) : [];
      const first = slides[0] || {};
      const items = list
        .slice(0, 6)
        .map((it) => txt(it.name ?? it.label ?? it.title ?? it.year ?? '', 12) + (it.value ? ` ${txt(it.value, 8)}${txt(it.unit, 4)}` : ''))
        .filter(Boolean);
      return {
        id: s.id,
        type: s.type,
        kind: KIND[s.type] || 'generic',
        title: txt(p.title) || txt(first.title),
        subtitle: txt(p.subtitle, 60) || txt(first.subtitle, 60),
        items,
      };
    });
}

export const PLAN_KEYS = ['A', 'B', 'C'] as const;

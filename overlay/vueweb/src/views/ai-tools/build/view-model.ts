import type { ExtCard, ExtSession, ExtTrial, ExtTurn } from '@/service/api/ext-build';
import type { AiToolCheckLevel } from '@/service/api/ai-tools';
import { WRONG_WHY } from '../shared/checks';
import { displayValue, isEmptyValue } from '../shared/binding';

/**
 * 说话生成扩展：会话 → 页面上要写的字。纯函数，不碰界面（view-model.test.ts 直接跑）。
 * 只写后台给了的；没给的写「暂时没有」或「按用量」，不估、不编。
 */

export const STEPS = ['说清楚', '看说明卡', '用照片试', '发布并挂上'] as const;

export type TrialVerdict = 'right' | 'wrong' | null;

export interface TrialRow {
  key: string;
  label: string;
  value: string;
  level: AiToolCheckLevel;
  levelText: string;
}

export interface TrialView {
  /** 没跑成的没有编号 */
  runId: number | null;
  facts: string[];
  photos: string[];
  rows: TrialRow[];
  warnings: string[];
  /** 没跑成的原因；空 = 跑成了 */
  error: string;
  verdict: TrialVerdict;
  /** 试过以后内容又改了，这次不算数 */
  stale: boolean;
}

export const CHECK_TEXT: Record<AiToolCheckLevel, string> = { ok: '校验通过', unknown: '请核对', review: '请核对', missing: '没认出' };

/** 点数最多两位小数，去掉多余的 0 */
export function pointText(n: number): string {
  return String(Math.round(n * 100) / 100);
}

/** 预计点数；没给就写「按用量」 */
export function costText(points: number | null | undefined): string {
  if (typeof points !== 'number') return '按用量扣点';
  return points > 0 ? `约 ${pointText(points)} 点` : '不扣点';
}

export function isPhotoInput(type: string): boolean {
  return type === 'image' || type === 'images';
}

export function isFileInput(type: string): boolean {
  return type === 'file' || type === 'files';
}

function urlsIn(value: unknown): string[] {
  const list = Array.isArray(value) ? value : [value];
  return list
    .map((v) => (v && typeof v === 'object' ? (v as { url?: unknown }).url : v))
    .filter((v): v is string => typeof v === 'string' && /^(https?:\/\/|\/|blob:)/.test(v));
}

/** 从一次试跑的输入里取出照片地址 */
export function photosOf(inputs: Record<string, unknown> | null | undefined, card: Pick<ExtCard, 'inputs'> | null): string[] {
  if (!inputs) return [];
  const keys = card?.inputs.filter((p) => isPhotoInput(p.type)).map((p) => p.key) ?? Object.keys(inputs);
  return keys.flatMap((k) => urlsIn(inputs[k]));
}

/** 一句话里带的照片 */
export function turnPhotos(turn: Pick<ExtTurn, 'payload'>): string[] {
  const p = turn.payload ?? {};
  return urlsIn(p.sample_images ?? p.images ?? []);
}

/** 用户最近发过的照片：试跑时先帮忙放上，不用再传一遍 */
export function latestPhotos(turns: ExtTurn[]): string[] {
  for (let i = turns.length - 1; i >= 0; i -= 1) {
    const list = turns[i].role === 'user' ? turnPhotos(turns[i]) : [];
    if (list.length) return list;
  }
  return [];
}

function levelOf(trial: ExtTrial, key: string): AiToolCheckLevel {
  const check = trial.checks?.[key];
  if (check) return check.level;
  if (isEmptyValue(trial.outputs?.[key])) return 'missing';
  const c = trial.confidence?.[key];
  return typeof c === 'number' && c < 0.6 ? 'review' : 'unknown';
}

function verdictOf(confirmed: boolean | null): TrialVerdict {
  if (confirmed === null || confirmed === undefined) return null;
  return confirmed ? 'right' : 'wrong';
}

export function trialView(s: Pick<ExtSession, 'card' | 'trial' | 'turns'>, sentInputs: Record<string, unknown> | null = null): TrialView | null {
  const t = s.trial;
  if (!t) return null;
  const outputs = s.card?.outputs ?? Object.keys(t.outputs ?? {}).map((key) => ({ key, label: key }));
  const failed = t.status === 'failed';
  const rows = failed
    ? []
    : outputs.map((o) => {
        const level = levelOf(t, o.key);
        const check = t.checks?.[o.key];
        return {
          key: o.key,
          label: o.label,
          value: isEmptyValue(t.outputs?.[o.key]) ? '' : displayValue(t.outputs?.[o.key]),
          level,
          levelText: (level === 'review' || level === 'missing') && check?.text ? check.text : CHECK_TEXT[level],
        };
      });
  const facts = [`第 ${Math.max(1, s.turns.filter((x) => x.kind === 'trial').length)} 次`];
  if (typeof t.duration_ms === 'number') facts.push(`用时 ${(t.duration_ms / 1000).toFixed(1)} 秒`);
  if (typeof t.points === 'number') facts.push(t.points > 0 ? `扣 ${pointText(t.points)} 点` : '没扣点');
  return {
    runId: t.run_id,
    facts,
    photos: photosOf(t.inputs ?? sentInputs, s.card),
    rows,
    warnings: failed ? [] : (t.warnings ?? []),
    error: failed ? t.message || t.error || '这次没跑成，请再试一次' : '',
    // 没跑成的谈不上对不对
    verdict: failed ? null : verdictOf(t.confirmed),
    stale: t.stale === true,
  };
}

/** 现在走到第几步（0 起；4 = 全做完） */
export function stepOf(s: Pick<ExtSession, 'status' | 'card' | 'trial'> | null): number {
  if (!s?.card) return s?.status === 'published' ? 4 : 0;
  if (s.status === 'published') return 4;
  if (!s.trial) return 1;
  return s.trial.status !== 'failed' && !s.trial.stale && s.trial.confirmed === true ? 3 : 2;
}

/** 不能发布的原因，一句话；能发布返回空串。后台同样会拦 */
export function publishWhy(s: ExtSession | null, doubt = false): string {
  if (!s?.card) return '先把要做什么说清楚，写出说明卡再试。';
  // 没跑成的也带 confirmed = false，那不是人说的不对
  const wrong = s.trial?.confirmed === false && s.trial.status !== 'failed' && !s.trial.stale;
  if (doubt || wrong) return `${WRONG_WHY}。`;
  if (s.can.publish) return '';
  const t = s.trial;
  if (!t) return '还没试过，先拿一张照片试一次，确认都对再发布。';
  if (t.stale) return '内容改过了，请再试一次，确认都对再发布。';
  if (t.status === 'failed') return '上次没试成，请再试一次，确认都对再发布。';
  if (t.confirmed !== true) return '试过了，请看看结果，点「都对」再发布。';
  return s.blocked?.message || '现在还不能发布，请稍后再试。';
}

export function pointsLine(points: ExtSession['points']): string {
  if (!points) return '';
  if (!points.total) return '到现在没有扣点';
  return `一共用了 ${pointText(points.total)} 点（对话 ${pointText(points.build)} 点，试跑 ${pointText(points.trial)} 点）`;
}

export function consentText(card: ExtCard): { ok: boolean; text: string } {
  const c = card.consent;
  if (!c) return { ok: true, text: card.personal_data ? '照片里有个人信息' : '不涉及个人信息' };
  if (c.ok) return { ok: true, text: '企业已同意' };
  const what = c.missing.map((m) => m.label).join('、');
  return { ok: false, text: `${c.can_grant ? '还没同意' : '要请企业超级管理员同意'}${what ? `：${what}` : ''}` };
}

/** 每次新请求的编号：重试用同一个，后台不会重复做 */
export function newToken(): string {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

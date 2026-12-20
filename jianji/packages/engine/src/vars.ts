import type { TemplateDoc } from './schema';

// 控制字符（保留 \n）、双向覆盖符、零宽字符（保留 ZWJ 以免拆坏 emoji）
const CONTROL_RE = /[\u0000-\u0009\u000B-\u001F\u007F-\u009F]/g;
const BIDI_RE = /[؜‎‏‪-‮⁦-⁩]/g;
const ZERO_WIDTH_RE = /[​‌⁠﻿]/g;

export function sanitizeText(s: string): string {
  return s.replace(/\r\n?/g, '\n').replace(CONTROL_RE, '').replace(BIDI_RE, '').replace(ZERO_WIDTH_RE, '');
}

export function codePointLength(s: string): number {
  let n = 0;
  for (const _ of s) n++;
  return n;
}

export interface VarIssue {
  key: string;
  code: 'missing' | 'too_long' | 'invalid_type' | 'invalid_image' | 'invalid_audio' | 'unknown';
  message: string;
}

export type ImageRef = { kind: 'url'; url: string } | { kind: 'asset'; id: string };
export type MediaRef = ImageRef | { kind: 'lib'; id: string };

export function parseImageRef(v: string): ImageRef | null {
  const s = v.trim();
  const m = /^asset:([A-Za-z0-9_-]{1,64})$/.exec(s);
  if (m) return { kind: 'asset', id: m[1] };
  if (s.length > 2048) return null;
  try {
    const u = new URL(s);
    if (u.protocol === 'https:' || u.protocol === 'http:') return { kind: 'url', url: u.toString() };
  } catch {
    /* 非法 URL */
  }
  return null;
}

/** 音频来源：URL、asset:ID，或模板里写死的 lib:内置音频 */
export function parseAudioRef(v: string, allowLib = true): MediaRef | null {
  const m = /^lib:([a-z0-9_]{1,32})$/.exec(v.trim());
  if (m) return allowLib ? { kind: 'lib', id: m[1] } : null;
  return parseImageRef(v);
}

/**
 * 校验并规范调用方传入的变量。
 * 文本：清洗控制字符后按 Unicode 码点计长；超长直接报错，不悄悄截断。
 * 图片：只接受 http(s) URL 或 asset:<id>，真正下载时还会做 SSRF 校验。
 */
export function resolveInputs(doc: TemplateDoc, input: Record<string, unknown> | undefined | null) {
  const values: Record<string, string> = {};
  const errors: VarIssue[] = [];
  const warnings: VarIssue[] = [];
  const src = input ?? {};
  for (const v of doc.variables) {
    let raw = src[v.key];
    if (typeof raw === 'number' || typeof raw === 'boolean') raw = String(raw);
    if (raw !== undefined && raw !== null && typeof raw !== 'string') {
      errors.push({ key: v.key, code: 'invalid_type', message: `变量 ${v.key} 必须是字符串` });
      continue;
    }
    let val = (raw as string | undefined | null) ?? '';
    if (v.type === 'text') val = sanitizeText(val);
    if (val === '') {
      if (v.default !== undefined) val = v.type === 'text' ? sanitizeText(v.default) : v.default;
      else if (v.required) {
        errors.push({ key: v.key, code: 'missing', message: `缺少必填变量 ${v.key}（${v.label}）` });
        continue;
      }
    }
    if (v.type === 'text') {
      const n = codePointLength(val);
      if (n > v.max_len) {
        errors.push({ key: v.key, code: 'too_long', message: `变量 ${v.key} 长度 ${n} 超过上限 ${v.max_len}` });
        continue;
      }
    } else if (v.type === 'image' && val !== '' && !parseImageRef(val)) {
      errors.push({ key: v.key, code: 'invalid_image', message: `变量 ${v.key} 应为图片 URL 或 asset:<素材ID>` });
      continue;
    } else if (v.type === 'audio' && val !== '' && !parseAudioRef(val)) {
      errors.push({ key: v.key, code: 'invalid_audio', message: `变量 ${v.key} 应为音频 URL、asset:<素材ID> 或 lib:<内置音频>` });
      continue;
    }
    values[v.key] = val;
  }
  const known = new Set(doc.variables.map((v) => v.key));
  for (const k of Object.keys(src)) {
    if (!known.has(k)) warnings.push({ key: k, code: 'unknown', message: `模板没有变量 ${k}，已忽略` });
  }
  return { values, errors, warnings };
}

export function interpolate(text: string, values: Record<string, string>): string {
  return text.replace(/\{\{([a-z][a-z0-9_]{0,31})\}\}/g, (_, k: string) => values[k] ?? '');
}

/** 图片 / 音频来源解析为最终引用（变量值或固定素材） */
export const resolveSrc = (src: string, values: Record<string, string>) => resolveImageSrc(src, values);

export function resolveImageSrc(src: string, values: Record<string, string>): string {
  const m = /^\{\{([a-z][a-z0-9_]{0,31})\}\}$/.exec(src);
  return m ? (values[m[1]] ?? '') : src;
}

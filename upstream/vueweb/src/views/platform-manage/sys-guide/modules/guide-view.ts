import type {
  GuideAudience,
  GuideBuildStats,
  GuideConfidence,
  GuideEntryPayload,
  GuideEntryStatus,
  GuideEvalReport,
  GuideRef,
  GuideSupport,
  GuideVerdictSupport,
} from '@/service/api/ai-guide';

/** 教程问答 / 教程资料库两页共用的纯函数与文案（node 可测：guide-view.test.ts） */

export type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

const SUPPORT: Record<GuideVerdictSupport, { label: string; type: TagType }> = {
  yes: { label: '支持', type: 'success' },
  partial: { label: '部分支持', type: 'warning' },
  no: { label: '不支持', type: 'danger' },
  unknown: { label: '不确定', type: 'info' },
  info: { label: '说明', type: 'primary' },
};

/** 认不出的值一律按「不确定」，不能误显示成支持 */
export function supportMeta(s: string | null | undefined): {
  key: GuideVerdictSupport;
  label: string;
  type: TagType;
} {
  const key = s && Object.hasOwn(SUPPORT, s) ? (s as GuideVerdictSupport) : 'unknown';
  return { key, ...SUPPORT[key] };
}

/** 逐项判断的标签：由几项功能拼出来的做法写「可以搭」，不说成系统已经支持 */
export function pointMeta(p: { support: string; basis?: string }): ReturnType<typeof supportMeta> {
  const meta = supportMeta(p.support);
  return p.basis === 'combined' && meta.key === 'yes' ? { ...meta, label: '可以搭' } : meta;
}

export const SUPPORT_OPTIONS = (['yes', 'partial', 'no'] as GuideSupport[]).map((value) => ({
  value,
  label: SUPPORT[value].label,
}));

export const AUDIENCE_LABEL: Record<GuideAudience, string> = {
  tenant: '可以转述给客户',
  platform: '仅平台内部',
};

export const CONFIDENCE_LABEL: Record<GuideConfidence, string> = {
  high: '已核实',
  medium: '部分核实',
  low: '推断，需再核实',
};

export const STATUS_LABEL: Record<GuideEntryStatus, string> = {
  active: '使用中',
  disabled: '已停用',
  removed: '已移除',
};

export const ROLE_OPTIONS = [
  { value: 'super_admin', label: '企业超级管理员' },
  { value: 'admin', label: '企业管理员' },
  { value: 'member', label: '普通员工' },
  { value: 'partner', label: '服务商' },
  { value: 'platform_admin', label: '平台管理员' },
];

export const PLAN_OPTIONS = [
  { value: 'free', label: '免费版' },
  { value: 'basic', label: '基础版' },
  { value: 'pro', label: '专业版' },
  { value: 'flagship', label: '旗舰版' },
];

export function labelsOf(values: string[], options: { value: string; label: string }[]): string {
  return values.map((v) => options.find((o) => o.value === v)?.label ?? v).join('、');
}

export const LIBRARY_PATH = '/platform-manage/sys-guide';

/** 站内地址：/ 开头、不是 //、没有协议和反斜杠（规则同后端 EntrySchema::safePath） */
export function isSafePath(path: unknown): path is string {
  return (
    typeof path === 'string' && /^\/(?!\/)[A-Za-z0-9_\-/?=&.%]*$/.test(path) && !path.includes('..')
  );
}

export function formatTime(iso: string | null | undefined): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '—';
  const two = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(d.getHours())}:${two(d.getMinutes())}`;
}

// ---------- 资料来源 ----------

export interface RefGroup {
  module: string;
  /** no 与正文里的 [1] [2] 对应 */
  items: { no: number; ref: GuideRef }[];
}

/** 来源按模块归到一起，编号保持和正文一致 */
export function groupRefs(refs: GuideRef[]): RefGroup[] {
  const groups = new Map<string, RefGroup>();
  refs.forEach((ref, i) => {
    const name = ref.module || '其他';
    const group = groups.get(name) ?? { module: name, items: [] };
    group.items.push({ no: i + 1, ref });
    groups.set(name, group);
  });
  return [...groups.values()];
}

// ---------- 资料条目：规整、表单、校验、对比 ----------

const LIST_KEYS = [
  'can',
  'cannot',
  'steps',
  'alternatives',
  'questions',
  'keywords',
  'related',
  'switches',
  'roles',
  'plans',
] as const;

export function emptyPayload(): GuideEntryPayload {
  return {
    title: '',
    support: 'yes',
    summary: '',
    can: [],
    cannot: [],
    steps: [],
    alternatives: [],
    questions: [],
    keywords: [],
    related: [],
    switches: [],
    plan_note: '',
    audience: 'tenant',
    roles: [],
    plans: [],
    confidence: 'medium',
    nav: [],
    images: [],
    sources: [],
  };
}

/** 老资料可能缺字段，补齐后页面不用到处判空；返回的是新对象，改它不影响原数据 */
export function normalizePayload(
  p: Partial<GuideEntryPayload> | null | undefined,
): GuideEntryPayload {
  const out = { ...emptyPayload(), ...JSON.parse(JSON.stringify(p ?? {})) } as GuideEntryPayload;
  LIST_KEYS.forEach((k) => {
    if (!Array.isArray(out[k])) out[k] = [];
  });
  (['nav', 'images', 'sources'] as const).forEach((k) => {
    if (!Array.isArray(out[k])) (out[k] as unknown[]) = [];
  });
  return out;
}

export function linesToList(text: string): string[] {
  return text
    .split(/\r?\n/)
    .map((s) => s.trim())
    .filter(Boolean);
}

/** 关键词允许用逗号、顿号分隔 */
export function wordsToList(text: string): string[] {
  return [
    ...new Set(
      text
        .split(/[\r\n,，、;；]+/)
        .map((s) => s.trim())
        .filter(Boolean),
    ),
  ];
}

/** 保存前的检查，规则同后端 EntrySchema::clean */
export function validatePayload(p: GuideEntryPayload): string[] {
  const errors: string[] = [];
  if (!p.title.trim()) errors.push('请填写能力名称');
  if (!p.summary.trim()) errors.push('请填写一句话结论');
  if (p.support === 'partial' && (!p.can.length || !p.cannot.length))
    errors.push('部分支持要同时写清能做什么、不能做什么');
  if (p.support === 'no' && !p.cannot.length) errors.push('不支持要写清做不到什么');
  if (p.support !== 'yes' && !p.alternatives.length) errors.push('部分支持或不支持要写替代做法');
  if (!p.questions.length) errors.push('至少写一个用户会怎么问');
  if (p.nav.some((n) => !n.label.trim() || !isSafePath(n.path.trim())))
    errors.push('站内入口要有名称，路径必须是以 / 开头的站内地址');
  return errors;
}

const FIELD_LABEL: [keyof GuideEntryPayload, string][] = [
  ['title', '能力名称'],
  ['support', '支持程度'],
  ['summary', '一句话结论'],
  ['can', '能做什么'],
  ['cannot', '不能做什么'],
  ['steps', '操作步骤'],
  ['alternatives', '替代做法'],
  ['nav', '站内入口'],
  ['images', '配图和视频'],
  ['audience', '使用范围'],
  ['roles', '谁能操作'],
  ['plans', '适用版本'],
  ['plan_note', '版本说明'],
  ['switches', '平台开关'],
  ['questions', '用户会怎么问'],
  ['keywords', '关键词'],
  ['related', '相关资料'],
  ['confidence', '核实程度'],
  ['sources', '依据'],
];

/** 一个字段写成几行文字，给对比用 */
export function fieldLines(p: GuideEntryPayload, key: keyof GuideEntryPayload): string[] {
  switch (key) {
    case 'support':
      return [supportMeta(p.support).label];
    case 'audience':
      return [AUDIENCE_LABEL[p.audience] ?? p.audience];
    case 'confidence':
      return [CONFIDENCE_LABEL[p.confidence] ?? p.confidence];
    case 'roles':
      return p.roles.length ? [labelsOf(p.roles, ROLE_OPTIONS)] : [];
    case 'plans':
      return p.plans.length ? [labelsOf(p.plans, PLAN_OPTIONS)] : [];
    case 'nav':
      return p.nav.map((n) => `${n.label}（${n.path}）`);
    case 'images':
      return p.images.map((i) => (i.caption ? `${i.caption}（${i.name}）` : i.name));
    case 'sources':
      return p.sources.map((s) => (s.note ? `${s.path}（${s.note}）` : s.path));
    default: {
      const v = p[key];
      if (Array.isArray(v)) return v as string[];
      return v ? [v as string] : [];
    }
  }
}

export interface PayloadDiff {
  key: string;
  label: string;
  /** only：另一边没有这一行，标出来 */
  mine: { text: string; only: boolean }[];
  code: { text: string; only: boolean }[];
}

/** 只列出不一样的字段，逐行标出差别 */
export function diffPayloads(mine: GuideEntryPayload, code: GuideEntryPayload): PayloadDiff[] {
  return FIELD_LABEL.flatMap(([key, label]) => {
    const a = fieldLines(mine, key);
    const b = fieldLines(code, key);
    if (JSON.stringify(a) === JSON.stringify(b)) return [];
    return [
      {
        key,
        label,
        mine: a.map((text) => ({ text, only: !b.includes(text) })),
        code: b.map((text) => ({ text, only: !a.includes(text) })),
      },
    ];
  });
}

// ---------- 配图 ----------

export const IMAGE_MAX_KB = 800;
export const VIDEO_MAX_MB = 4;
const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

export const isVideo = (name: string): boolean => /\.mp4$/i.test(name);

export function imageFileError(file: { type: string; size: number }): string | null {
  if (file.type === 'video/mp4') {
    return file.size > VIDEO_MAX_MB * 1024 * 1024
      ? `视频不能超过 ${VIDEO_MAX_MB} MB，请剪短或压缩后再传`
      : null;
  }
  if (!IMAGE_TYPES.includes(file.type)) return '只支持 PNG、JPG、WebP 图片和 MP4 视频';
  if (file.size > IMAGE_MAX_KB * 1024) return `图片不能超过 ${IMAGE_MAX_KB} KB，请压缩后再传`;
  return null;
}

// ---------- 重建结果 ----------

export function buildSummary(s: Partial<GuideBuildStats> | null | undefined): string {
  const n = (v: unknown) => Number(v) || 0;
  const parts = [
    n(s?.added) && `新增 ${s?.added} 条`,
    n(s?.updated) && `更新 ${s?.updated} 条`,
    n(s?.removed) && `移除 ${s?.removed} 条`,
    n(s?.conflicts) && `${s?.conflicts} 条需要你选版本`,
    n(s?.images) && `配图和视频 ${s?.images} 个`,
  ].filter(Boolean);
  return parts.length ? parts.join('，') : `没有变化（共 ${n(s?.unchanged)} 条）`;
}

/** 重建后需要管理员知道的异常；没有就是空 */
export function buildWarning(s: Partial<GuideBuildStats> | null | undefined): string {
  if (!s) return '';
  if (s.semantic === false) return '按意思查找暂时不可用，目前只按关键词查，答案可能不全';
  if (Number(s.embed_missing) > 0)
    return `有 ${s.embed_missing} 条资料还不能按意思查到，请稍后再重建一次`;
  return '';
}

// ---------- 质量评测 ----------

export interface EvalType {
  name: string;
  total: number;
  passed: number;
}

export interface EvalWrong {
  id: string;
  type: string;
  question: string;
  expected: string;
  actual: string;
  reason: string;
}

export interface EvalView {
  createdAt: string | null;
  total: number;
  passed: number;
  /** 百分比，保留一位小数 */
  score: number;
  types: EvalType[];
  wrong: EvalWrong[];
}

type Loose = Record<string, unknown>;

const asList = (v: unknown): Loose[] =>
  Array.isArray(v) ? v.filter((x): x is Loose => Boolean(x) && typeof x === 'object') : [];

function pick(o: Loose, keys: string[]): unknown {
  const key = keys.find((k) => o[k] !== undefined && o[k] !== null && o[k] !== '');
  return key ? o[key] : undefined;
}

function words(v: unknown): string {
  if (v === undefined || v === null) return '';
  if (Array.isArray(v)) return v.map(words).filter(Boolean).join('；');
  if (typeof v === 'object') return JSON.stringify(v);
  const s = String(v);
  return Object.hasOwn(SUPPORT, s) ? SUPPORT[s as GuideVerdictSupport].label : s;
}

const PASS_KEYS = ['pass', 'passed', 'ok', 'correct'];
const TYPE_KEYS = ['type_label', 'type', 'category', 'kind'];

/**
 * 评测报告 → 页面要的几个数。
 * 有逐题结果就以逐题为准（分数、题型都从它数出来，不会和清单对不上）；没有时才用 summary 里写的数字。
 */
export function normalizeEval(report: GuideEvalReport): EvalView {
  const raw = report.results;
  const rows = asList(
    typeof raw === 'object' && raw && !Array.isArray(raw) ? (raw as Loose).items : raw,
  );
  const summary: Loose = report.summary ?? {};
  const types = new Map<string, EvalType>();
  const wrong: EvalWrong[] = [];

  rows.forEach((r, i) => {
    const type = words(pick(r, TYPE_KEYS)) || '其他';
    const ok = pick(r, PASS_KEYS) === true || pick(r, PASS_KEYS) === 1;
    const t = types.get(type) ?? { name: type, total: 0, passed: 0 };
    t.total += 1;
    if (ok) t.passed += 1;
    types.set(type, t);
    if (!ok) {
      wrong.push({
        id: words(pick(r, ['id', 'no'])) || String(i + 1),
        type,
        question: words(pick(r, ['question', 'q'])),
        expected: words(pick(r, ['expected', 'expect', 'expected_support'])),
        actual: words(pick(r, ['actual', 'got', 'support', 'answer'])),
        reason: words(pick(r, ['reason', 'why', 'errors', 'note'])),
      });
    }
  });

  if (!rows.length) {
    const by = pick(summary, ['by_type', 'types', 'by_category', 'by_kind']);
    const list: [string, Loose][] = Array.isArray(by)
      ? asList(by).map((x) => [words(pick(x, ['name', ...TYPE_KEYS])), x])
      : Object.entries((by as Record<string, Loose>) ?? {});
    list.forEach(([name, v]) => {
      types.set(name, {
        name,
        total: Number(v?.total) || 0,
        passed: Number(pick(v ?? {}, PASS_KEYS)) || 0,
      });
    });
  }

  const total = rows.length || Number(summary.total) || 0;
  const passed = rows.length
    ? rows.length - wrong.length
    : Number(pick(summary, [...PASS_KEYS, 'right'])) || 0;
  return {
    createdAt: report.created_at,
    total,
    passed,
    score: total ? Math.round((passed / total) * 1000) / 10 : 0,
    types: [...types.values()],
    wrong,
  };
}

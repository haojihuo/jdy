import { z } from 'zod';
import { qrMatrix } from './qr';

/** 引擎版本：渲染逻辑有不兼容变更时递增，已发布版本记录它以便回溯 */
export const ENGINE_VERSION = 2;

export const FONT_FAMILIES = ['Noto Sans SC', 'Noto Serif SC'] as const;
export const FONT_WEIGHTS = [400, 500, 700] as const;
export const ASPECTS = ['16:9', '9:16', '1:1', '4:3', '3:4'] as const;
export const ASPECT_POLICIES = ['reject', 'pad', 'crop'] as const;
export const ENTER_TYPES = ['none', 'fade', 'slide_up', 'slide_down', 'slide_left', 'slide_right', 'zoom', 'pop', 'typewriter', 'count_up'] as const;
export const EXIT_TYPES = ['none', 'fade', 'slide_up', 'slide_down', 'slide_left', 'slide_right', 'zoom', 'pop'] as const;
/** 显示期间持续循环的动画 */
export const LOOP_TYPES = ['none', 'pulse', 'blink', 'shake', 'float', 'spin', 'breathe'] as const;
export const STICKER_IDS = ['star', 'burst', 'heart', 'arrow', 'check', 'bolt', 'crown', 'bubble', 'pin', 'play', 'ribbon', 'sparkle'] as const;
export const SHAPES = ['rect', 'ellipse'] as const;
export const QR_ECL = ['L', 'M', 'Q', 'H'] as const;

/** 内置音效与背景音乐（服务端程序合成，无版权风险）。引用方式 lib:<id> */
export const AUDIO_LIBRARY = [
  { id: 'sfx_ding', label: '叮', kind: 'sfx' },
  { id: 'sfx_pop', label: '啵', kind: 'sfx' },
  { id: 'sfx_whoosh', label: '嗖', kind: 'sfx' },
  { id: 'sfx_click', label: '咔哒', kind: 'sfx' },
  { id: 'sfx_impact', label: '重击', kind: 'sfx' },
  { id: 'sfx_coin', label: '金币', kind: 'sfx' },
  { id: 'sfx_sparkle', label: '闪光', kind: 'sfx' },
  { id: 'sfx_riser', label: '上升', kind: 'sfx' },
  { id: 'bgm_bright', label: '轻快（120 BPM）', kind: 'bgm' },
  { id: 'bgm_tech', label: '科技（110 BPM）', kind: 'bgm' },
  { id: 'bgm_warm', label: '温暖（80 BPM）', kind: 'bgm' },
] as const;
export type LibraryId = (typeof AUDIO_LIBRARY)[number]['id'];
export const LIBRARY_IDS = new Set<string>(AUDIO_LIBRARY.map((a) => a.id));

export const LIMITS = {
  layers: 50,
  variables: 30,
  textLength: 500,
  qrLength: 500,
  labelLength: 12,
  audioTracks: 8,
  maxSeconds: 36000,
} as const;

const color = z.string().regex(/^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/, '颜色格式应为 #RRGGBB 或 #RRGGBBAA');
const unit = z.number().finite().min(0).max(1);
const seconds = z.number().finite().min(0).max(LIMITS.maxSeconds);
const volume = z.number().finite().min(0).max(2);

export const varKeyRe = /^[a-z][a-z0-9_]{0,31}$/;
const VAR_REF = String.raw`\{\{[a-z][a-z0-9_]{0,31}\}\}`;
const ASSET_REF = 'asset:[A-Za-z0-9_-]{1,64}';
export const IMAGE_SRC_RE = new RegExp(`^(${VAR_REF}|${ASSET_REF})?$`);
export const AUDIO_SRC_RE = new RegExp(`^(${VAR_REF}|${ASSET_REF}|lib:[a-z0-9_]{1,32})?$`);

export const TimingSchema = z.object({
  in: seconds,
  out: seconds,
  anchor: z.enum(['start', 'end']).default('start'),
});

const EnterSchema = z.object({ type: z.enum(ENTER_TYPES), dur: z.number().finite().min(0).max(10) });
const ExitSchema = z.object({ type: z.enum(EXIT_TYPES), dur: z.number().finite().min(0).max(10) });
const LoopSchema = z.object({ type: z.enum(LOOP_TYPES), speed: z.number().finite().min(0.1).max(5).default(1) });
export const SfxSchema = z.object({
  src: z.string().max(100).regex(AUDIO_SRC_RE, '音效来源应为 {{变量}}、asset:ID 或 lib:内置音效'),
  volume: volume.default(1),
});

const LayerBase = {
  id: z.string().regex(/^[A-Za-z0-9_-]{1,32}$/),
  name: z.string().max(60),
  x: unit,
  y: unit,
  w: z.number().finite().min(0.01).max(1),
  opacity: unit.default(1),
  rotation: z.number().finite().min(-180).max(180).default(0),
  time: TimingSchema,
  enter: EnterSchema,
  exit: ExitSchema,
  loop: LoopSchema.default({ type: 'none', speed: 1 }),
  /** 图层出现时播放的音效 */
  sfx: SfxSchema.nullable().default(null),
};

export const TextLayerSchema = z.object({
  ...LayerBase,
  type: z.literal('text'),
  text: z.string().max(LIMITS.textLength),
  font: z.object({
    family: z.enum(FONT_FAMILIES),
    weight: z.union([z.literal(400), z.literal(500), z.literal(700)]),
    size: z.number().finite().min(0.005).max(0.5),
    color,
    align: z.enum(['left', 'center', 'right']).default('center'),
    line_height: z.number().finite().min(0.8).max(3).default(1.25),
  }),
  stroke: z.object({ enabled: z.boolean(), color, width: z.number().finite().min(0).max(0.5) }),
  shadow: z.object({ enabled: z.boolean(), color }),
  bg: z.object({
    enabled: z.boolean(),
    color,
    padding: z.number().finite().min(0).max(2),
    radius: z.number().finite().min(0).max(1),
  }),
  overflow: z.enum(['shrink', 'ellipsis', 'wrap']).default('shrink'),
  min_scale: z.number().finite().min(0.3).max(1).default(0.6),
  max_lines: z.number().int().min(1).max(10).default(2),
});

export const ImageLayerSchema = z.object({
  ...LayerBase,
  type: z.literal('image'),
  /** "{{变量名}}" 或 "asset:<素材ID>" */
  src: z.string().max(300).regex(IMAGE_SRC_RE, '图片来源应为 {{变量}} 或 asset:ID'),
  radius: z.number().finite().min(0).max(0.5).default(0),
});

/** 形状：矩形 / 椭圆，可渐变填充、描边，常用作字幕条底板、高亮框 */
export const ShapeLayerSchema = z.object({
  ...LayerBase,
  type: z.literal('shape'),
  shape: z.enum(SHAPES),
  /** 高度，占画布高的比例 */
  h: z.number().finite().min(0.002).max(1),
  fill: z.object({
    enabled: z.boolean(),
    color,
    /** 渐变终点色；null 为纯色 */
    color2: color.nullable().default(null),
    /** 渐变角度（度，0 = 从左到右） */
    angle: z.number().finite().min(-360).max(360).default(0),
  }),
  stroke: z.object({ enabled: z.boolean(), color, width: z.number().finite().min(0).max(0.1) }),
  /** 圆角，占短边的比例 */
  radius: z.number().finite().min(0).max(0.5).default(0),
});

/** 内置矢量贴纸，可改颜色，可带一行短文字（如“限时优惠”） */
export const StickerLayerSchema = z.object({
  ...LayerBase,
  type: z.literal('sticker'),
  sticker: z.enum(STICKER_IDS),
  color,
  color2: color,
  label: z.string().max(LIMITS.labelLength * 3).default(''),
  label_color: color.default('#ffffff'),
});

/** 二维码：内容可用变量（每家机构不同的链接） */
export const QrLayerSchema = z.object({
  ...LayerBase,
  type: z.literal('qrcode'),
  content: z.string().max(LIMITS.qrLength),
  fg: color.default('#000000'),
  bg: color.default('#ffffff'),
  /** 静区宽度（模块数） */
  margin: z.number().int().min(0).max(4).default(2),
  ecl: z.enum(QR_ECL).default('M'),
});

/** 打码区域：作用在底片上（叠加层之下），出片由 FFmpeg 处理 */
export const MosaicLayerSchema = z.object({
  ...LayerBase,
  type: z.literal('mosaic'),
  h: z.number().finite().min(0.01).max(1),
  mode: z.enum(['blur', 'pixelate']),
  /** 1~100 */
  strength: z.number().finite().min(1).max(100).default(50),
});

export const LayerSchema = z.discriminatedUnion('type', [TextLayerSchema, ImageLayerSchema, ShapeLayerSchema, StickerLayerSchema, QrLayerSchema, MosaicLayerSchema]);

export const AudioTrackSchema = z.object({
  id: z.string().regex(/^[A-Za-z0-9_-]{1,32}$/),
  name: z.string().max(60),
  src: z.string().max(100).regex(AUDIO_SRC_RE, '音频来源应为 {{变量}}、asset:ID 或 lib:内置音乐'),
  time: TimingSchema,
  /** 从音频文件第几秒开始用 */
  offset: seconds.default(0),
  volume: volume.default(1),
  fade_in: z.number().finite().min(0).max(10).default(0),
  fade_out: z.number().finite().min(0).max(10).default(0),
  loop: z.boolean().default(false),
  /** 原视频有声音时自动压低本轨 */
  duck: z.boolean().default(false),
});

export const AudioSchema = z.object({
  /** 原视频声音音量 */
  base_volume: volume.default(1),
  /** 响度统一到 -16 LUFS */
  normalize: z.boolean().default(false),
  tracks: z.array(AudioTrackSchema).max(LIMITS.audioTracks).default([]),
});

export const VariableSchema = z.object({
  key: z.string().regex(varKeyRe, '变量名只能用小写字母、数字、下划线，且以字母开头'),
  label: z.string().min(1).max(40),
  type: z.enum(['text', 'image', 'audio']),
  required: z.boolean().default(true),
  default: z.string().max(LIMITS.textLength).optional(),
  max_len: z.number().int().min(1).max(LIMITS.textLength).default(50),
});

export const TemplateDocSchema = z
  .object({
    schema_version: z.literal(1),
    canvas: z.object({
      aspect: z.enum(ASPECTS),
      aspect_policy: z.enum(ASPECT_POLICIES).default('reject'),
      ref_duration: z.number().finite().min(0.1).max(LIMITS.maxSeconds),
    }),
    variables: z.array(VariableSchema).max(LIMITS.variables),
    layers: z.array(LayerSchema).max(LIMITS.layers),
    audio: AudioSchema.default({ base_volume: 1, normalize: false, tracks: [] }),
  })
  .superRefine((doc, ctx) => {
    const keys = new Set<string>();
    doc.variables.forEach((v, i) => {
      if (keys.has(v.key)) ctx.addIssue({ code: 'custom', path: ['variables', i, 'key'], message: `变量名 ${v.key} 重复` });
      keys.add(v.key);
    });
    const ids = new Set<string>();
    const badLib = (src: string | undefined, path: (string | number)[], name: string) => {
      if (src?.startsWith('lib:') && !LIBRARY_IDS.has(src.slice(4))) ctx.addIssue({ code: 'custom', path, message: `「${name}」引用了不存在的内置音频 ${src}` });
    };
    doc.layers.forEach((l, i) => {
      if (ids.has(l.id)) ctx.addIssue({ code: 'custom', path: ['layers', i, 'id'], message: `图层 ID ${l.id} 重复` });
      ids.add(l.id);
      if (l.time.out <= l.time.in) ctx.addIssue({ code: 'custom', path: ['layers', i, 'time'], message: `图层「${l.name}」出点必须晚于入点` });
      badLib(l.sfx?.src, ['layers', i, 'sfx'], l.name);
    });
    doc.audio.tracks.forEach((a, i) => {
      if (ids.has(a.id)) ctx.addIssue({ code: 'custom', path: ['audio', 'tracks', i, 'id'], message: `音频轨 ID ${a.id} 重复` });
      ids.add(a.id);
      if (a.time.out <= a.time.in) ctx.addIssue({ code: 'custom', path: ['audio', 'tracks', i, 'time'], message: `音频轨「${a.name}」出点必须晚于入点` });
      badLib(a.src, ['audio', 'tracks', i, 'src'], a.name);
    });
  });

export type TemplateDoc = z.infer<typeof TemplateDocSchema>;
export type Layer = z.infer<typeof LayerSchema>;
export type TextLayer = z.infer<typeof TextLayerSchema>;
export type ImageLayer = z.infer<typeof ImageLayerSchema>;
export type ShapeLayer = z.infer<typeof ShapeLayerSchema>;
export type StickerLayer = z.infer<typeof StickerLayerSchema>;
export type QrLayer = z.infer<typeof QrLayerSchema>;
export type MosaicLayer = z.infer<typeof MosaicLayerSchema>;
export type AudioTrack = z.infer<typeof AudioTrackSchema>;
export type Sfx = z.infer<typeof SfxSchema>;
export type VariableDef = z.infer<typeof VariableSchema>;
export type EnterType = (typeof ENTER_TYPES)[number];
export type ExitType = (typeof EXIT_TYPES)[number];
export type LoopType = (typeof LOOP_TYPES)[number];
export type StickerId = (typeof STICKER_IDS)[number];
export type Aspect = (typeof ASPECTS)[number];

export function aspectRatio(a: Aspect): number {
  const [w, h] = a.split(':').map(Number);
  return w / h;
}

export function emptyTemplate(aspect: Aspect = '16:9'): TemplateDoc {
  return {
    schema_version: 1,
    canvas: { aspect, aspect_policy: 'reject', ref_duration: 10 },
    variables: [],
    layers: [],
    audio: { base_volume: 1, normalize: false, tracks: [] },
  };
}

export interface Issue {
  path: string;
  message: string;
}

export function parseTemplate(input: unknown): { ok: true; doc: TemplateDoc } | { ok: false; issues: Issue[] } {
  const r = TemplateDocSchema.safeParse(input);
  if (r.success) return { ok: true, doc: r.data };
  return {
    ok: false,
    issues: r.error.issues.slice(0, 50).map((i) => ({ path: i.path.join('.'), message: i.message })),
  };
}

/** 一个变量引用出现的位置及期望的变量类型 */
export interface VarSlot {
  owner: string;
  path: string;
  value: string;
  expect: 'text' | 'image' | 'audio';
  /** 整段只能是单个变量（图片 / 音频来源） */
  whole: boolean;
}

/** 模板里所有可能引用变量的字符串 */
export function varSlots(doc: TemplateDoc): VarSlot[] {
  const out: VarSlot[] = [];
  doc.layers.forEach((l, i) => {
    const p = `layers.${i}`;
    if (l.type === 'text') out.push({ owner: l.name, path: p, value: l.text, expect: 'text', whole: false });
    if (l.type === 'image') out.push({ owner: l.name, path: p, value: l.src, expect: 'image', whole: true });
    if (l.type === 'sticker') out.push({ owner: l.name, path: p, value: l.label, expect: 'text', whole: false });
    if (l.type === 'qrcode') out.push({ owner: l.name, path: p, value: l.content, expect: 'text', whole: false });
    if (l.sfx) out.push({ owner: l.name, path: `${p}.sfx`, value: l.sfx.src, expect: 'audio', whole: true });
  });
  doc.audio.tracks.forEach((a, i) => out.push({ owner: a.name, path: `audio.tracks.${i}`, value: a.src, expect: 'audio', whole: true }));
  return out;
}

const VAR_RE = /\{\{([a-z][a-z0-9_]{0,31})\}\}/g;

/** 引用了哪些变量 */
export function referencedKeys(doc: TemplateDoc): Set<string> {
  const out = new Set<string>();
  for (const s of varSlots(doc)) for (const m of s.value.matchAll(VAR_RE)) out.add(m[1]);
  return out;
}

const TYPE_LABEL = { text: '文本', image: '图片', audio: '音频' } as const;

/** 发布前检查：错误阻止发布，警告只提示 */
export function lintTemplate(doc: TemplateDoc): { errors: Issue[]; warnings: Issue[] } {
  const errors: Issue[] = [];
  const warnings: Issue[] = [];
  const vars = new Map(doc.variables.map((v) => [v.key, v]));
  const used = referencedKeys(doc);
  for (const s of varSlots(doc)) {
    for (const m of s.value.matchAll(/\{\{([^}]*)\}\}/g)) {
      const v = vars.get(m[1]);
      if (!v) errors.push({ path: s.path, message: `「${s.owner}」引用了不存在的变量 {{${m[1]}}}` });
      else if (v.type !== s.expect) errors.push({ path: s.path, message: `「${s.owner}」这里需要${TYPE_LABEL[s.expect]}变量，{{${m[1]}}} 是${TYPE_LABEL[v.type]}变量` });
    }
  }
  doc.layers.forEach((l, i) => {
    const p = `layers.${i}`;
    if (l.type === 'image' && !l.src) errors.push({ path: p, message: `图片图层「${l.name}」没有设置图片来源` });
    if (l.type === 'text' && !l.text.trim()) warnings.push({ path: p, message: `文字图层「${l.name}」内容为空` });
    if (l.type === 'qrcode' && !l.content.trim()) errors.push({ path: p, message: `二维码图层「${l.name}」没有设置内容` });
    if (l.type === 'qrcode' && l.content.trim() && !/\{\{/.test(l.content) && !qrMatrix(l.content, l.ecl))
      errors.push({ path: p, message: `二维码图层「${l.name}」内容过长，超出二维码容量（可降低容错等级）` });
    if (l.sfx && !l.sfx.src) errors.push({ path: `${p}.sfx`, message: `图层「${l.name}」开启了音效但没有选择音效` });
    if (l.type === 'sticker' && [...l.label.replace(VAR_RE, '')].length > LIMITS.labelLength)
      warnings.push({ path: p, message: `贴纸「${l.name}」的文字超过 ${LIMITS.labelLength} 个字，会被缩小` });
    const len = l.time.out - l.time.in;
    if (l.enter.dur + l.exit.dur > len + 1e-6) warnings.push({ path: p, message: `图层「${l.name}」进入和退出动画总时长超过了显示时长，将按比例压缩` });
    if (l.time.in >= doc.canvas.ref_duration) warnings.push({ path: p, message: `图层「${l.name}」入点超出示例视频时长` });
  });
  doc.audio.tracks.forEach((a, i) => {
    if (!a.src) errors.push({ path: `audio.tracks.${i}`, message: `音频轨「${a.name}」没有设置音频来源` });
    if (a.fade_in + a.fade_out > a.time.out - a.time.in + 1e-6) warnings.push({ path: `audio.tracks.${i}`, message: `音频轨「${a.name}」淡入淡出总时长超过了播放时长` });
  });
  for (const v of doc.variables) {
    if (!used.has(v.key)) warnings.push({ path: `variables`, message: `变量 {{${v.key}}} 没有被任何图层使用` });
    if (v.default !== undefined && v.type === 'text' && [...v.default].length > v.max_len)
      errors.push({ path: 'variables', message: `变量 {{${v.key}}} 的默认值超过长度上限 ${v.max_len}` });
  }
  return { errors, warnings };
}

/** 对外暴露给调用方的变量说明 */
export function variableSchema(doc: TemplateDoc) {
  return doc.variables.map((v) => ({
    key: v.key,
    label: v.label,
    type: v.type,
    required: v.required && v.default === undefined,
    max_len: v.type === 'text' ? v.max_len : undefined,
    default: v.default,
  }));
}

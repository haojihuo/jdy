import type {
  Aspect, AudioTrack, ImageLayer, Layer, MosaicLayer, QrLayer, ShapeLayer, StickerId, StickerLayer, TemplateDoc, TextLayer, VariableDef,
} from '@zhenyin/engine';

export const FPS = 25;

export const ENTER_LABEL: Record<string, string> = {
  none: '无', fade: '淡入', slide_up: '向上滑入', slide_down: '向下滑入', slide_left: '向左滑入', slide_right: '向右滑入', zoom: '缩放弹出', pop: '回弹弹出', typewriter: '打字机', count_up: '数字滚动',
};
export const EXIT_LABEL: Record<string, string> = {
  none: '无', fade: '淡出', slide_up: '向上滑出', slide_down: '向下滑出', slide_left: '向左滑出', slide_right: '向右滑出', zoom: '缩小消失', pop: '回弹收起',
};
export const LOOP_LABEL: Record<string, string> = {
  none: '无', pulse: '脉冲缩放', blink: '闪烁', shake: '摇摆', float: '上下漂浮', spin: '旋转', breathe: '呼吸（明暗）',
};
export const TYPE_LABEL: Record<Layer['type'], string> = { text: '文字', image: '图片', shape: '形状', sticker: '贴纸', qrcode: '二维码', mosaic: '打码' };
export const TYPE_ICON: Record<Layer['type'], string> = { text: 'T', image: '▣', shape: '■', sticker: '★', qrcode: '▦', mosaic: '▒' };
export const ASPECT_LABEL: Record<string, string> = { '16:9': '16:9 横版', '9:16': '9:16 竖版', '1:1': '1:1 方形', '4:3': '4:3', '3:4': '3:4' };
export const POLICY_LABEL: Record<string, string> = { reject: '比例不符时报错', pad: '比例不符时加黑边', crop: '比例不符时居中裁切' };

export function canvasSize(aspect: Aspect): { w: number; h: number } {
  switch (aspect) {
    case '16:9': return { w: 1280, h: 720 };
    case '9:16': return { w: 720, h: 1280 };
    case '1:1': return { w: 1080, h: 1080 };
    case '4:3': return { w: 1280, h: 960 };
    case '3:4': return { w: 960, h: 1280 };
  }
}

export const snapT = (t: number) => Math.round(t * FPS) / FPS;
export const clamp = (v: number, a: number, b: number) => Math.max(a, Math.min(b, v));

export function timecode(t: number): string {
  const f = Math.round(Math.max(0, t) * FPS);
  const s = Math.floor(f / FPS);
  const p = (n: number) => String(n).padStart(2, '0');
  return `${p(Math.floor(s / 3600))}:${p(Math.floor((s % 3600) / 60))}:${p(s % 60)}:${p(f % FPS)}`;
}

/** 图层与音频轨共用一个 ID 空间（选中状态只存一个 ID） */
function uid(doc: TemplateDoc, prefix = 'l'): string {
  const ids = new Set([...doc.layers.map((l) => l.id), ...doc.audio.tracks.map((a) => a.id)]);
  for (let i = doc.layers.length + doc.audio.tracks.length + 1; ; i++) if (!ids.has(`${prefix}${i}`)) return `${prefix}${i}`;
}
export const newId = uid;

function window3s(doc: TemplateDoc, t: number) {
  const D = doc.canvas.ref_duration;
  const start = snapT(clamp(t, 0, Math.max(0, D - 0.5)));
  return { in: start, out: snapT(Math.min(D, start + 3)), anchor: 'start' as const };
}

const common = (doc: TemplateDoc, t: number) => ({
  opacity: 1, rotation: 0, time: window3s(doc, t),
  enter: { type: 'fade' as const, dur: 0.4 }, exit: { type: 'fade' as const, dur: 0.4 },
  loop: { type: 'none' as const, speed: 1 }, sfx: null,
});
const count = (doc: TemplateDoc, type: Layer['type']) => doc.layers.filter((l) => l.type === type).length + 1;

export function newTextLayer(doc: TemplateDoc, t: number): TextLayer {
  return {
    id: uid(doc), name: `文字 ${count(doc, 'text')}`, type: 'text', text: '双击编辑文字', x: 0.5, y: 0.5, w: 0.6, ...common(doc, t),
    font: { family: 'Noto Sans SC', weight: 700, size: 0.06, color: '#ffffff', align: 'center', line_height: 1.25 },
    stroke: { enabled: true, color: '#000000', width: 0.06 },
    shadow: { enabled: false, color: '#00000099' },
    bg: { enabled: false, color: '#000000aa', padding: 0.3, radius: 0.2 },
    overflow: 'shrink', min_scale: 0.6, max_lines: 2,
  };
}

export function newImageLayer(doc: TemplateDoc, t: number, src: string): ImageLayer {
  return { id: uid(doc), name: `图片 ${count(doc, 'image')}`, type: 'image', src, x: 0.85, y: 0.15, w: 0.15, radius: 0, ...common(doc, t) };
}

export function newShapeLayer(doc: TemplateDoc, t: number): ShapeLayer {
  return {
    id: uid(doc), name: `形状 ${count(doc, 'shape')}`, type: 'shape', shape: 'rect', x: 0.5, y: 0.82, w: 0.7, h: 0.12, radius: 0.25, ...common(doc, t),
    enter: { type: 'slide_right', dur: 0.4 },
    fill: { enabled: true, color: '#2b58dc', color2: '#7a3cff', angle: 0 },
    stroke: { enabled: false, color: '#ffffff', width: 0.004 },
  };
}

export function newStickerLayer(doc: TemplateDoc, t: number, sticker: StickerId = 'burst'): StickerLayer {
  return {
    id: uid(doc), name: `贴纸 ${count(doc, 'sticker')}`, type: 'sticker', sticker, x: 0.85, y: 0.25, w: 0.14, ...common(doc, t),
    enter: { type: 'pop', dur: 0.5 }, loop: { type: 'pulse', speed: 1 },
    color: '#ff3b5c', color2: '#ffd23f', label: sticker === 'burst' ? '限时优惠' : '', label_color: '#ffffff',
  };
}

export function newQrLayer(doc: TemplateDoc, t: number): QrLayer {
  const linkVar = doc.variables.find((v) => v.type === 'text' && /link|url|qr/.test(v.key));
  return {
    id: uid(doc), name: `二维码 ${count(doc, 'qrcode')}`, type: 'qrcode', content: linkVar ? `{{${linkVar.key}}}` : 'https://example.com',
    x: 0.85, y: 0.75, w: 0.14, fg: '#000000', bg: '#ffffff', margin: 2, ecl: 'M', ...common(doc, t),
  };
}

export function newMosaicLayer(doc: TemplateDoc, t: number): MosaicLayer {
  return {
    id: uid(doc), name: `打码 ${count(doc, 'mosaic')}`, type: 'mosaic', mode: 'pixelate', strength: 50, x: 0.5, y: 0.5, w: 0.2, h: 0.2, ...common(doc, t),
    enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 },
  };
}

export function newAudioTrack(doc: TemplateDoc, src: string): AudioTrack {
  const D = doc.canvas.ref_duration;
  const n = doc.audio.tracks.length + 1;
  return {
    id: uid(doc, 'a'), name: `音频 ${n}`, src, time: { in: 0, out: snapT(D), anchor: 'start' },
    offset: 0, volume: 0.6, fade_in: 0.5, fade_out: 1, loop: src.startsWith('lib:bgm'), duck: true,
  };
}

export function newVariable(doc: TemplateDoc, type: 'text' | 'image' | 'audio'): VariableDef {
  const keys = new Set(doc.variables.map((v) => v.key));
  let i = 1;
  while (keys.has(`${type}${i}`)) i++;
  const label = { text: '文本', image: '图片', audio: '音频' }[type];
  return { key: `${type}${i}`, label: `${label} ${i}`, type, required: type === 'text', max_len: type === 'text' ? 30 : 50, default: undefined };
}

export function updateLayer(doc: TemplateDoc, id: string, patch: (l: Layer) => Layer): TemplateDoc {
  return { ...doc, layers: doc.layers.map((l) => (l.id === id ? patch(l) : l)) };
}

export function updateTrack(doc: TemplateDoc, id: string, patch: (a: AudioTrack) => AudioTrack): TemplateDoc {
  return { ...doc, audio: { ...doc.audio, tracks: doc.audio.tracks.map((a) => (a.id === id ? patch(a) : a)) } };
}

/** 重命名变量时同步替换图层、音效、音频轨里的引用 */
export function renameVariable(doc: TemplateDoc, from: string, to: string): TemplateDoc {
  const re = new RegExp(`\\{\\{${from}\\}\\}`, 'g');
  const r = (s: string) => s.replace(re, `{{${to}}}`);
  return {
    ...doc,
    variables: doc.variables.map((v) => (v.key === from ? { ...v, key: to } : v)),
    layers: doc.layers.map((l) => {
      const sfx = l.sfx ? { ...l.sfx, src: r(l.sfx.src) } : null;
      switch (l.type) {
        case 'text': return { ...l, sfx, text: r(l.text) };
        case 'image': return { ...l, sfx, src: r(l.src) };
        case 'sticker': return { ...l, sfx, label: r(l.label) };
        case 'qrcode': return { ...l, sfx, content: r(l.content) };
        default: return { ...l, sfx };
      }
    }),
    audio: { ...doc.audio, tracks: doc.audio.tracks.map((a) => ({ ...a, src: r(a.src) })) },
  };
}

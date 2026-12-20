import { animState, countText, isAnimating, resolveWindow, type AnimState, type Window } from './anim';
import { qrMatrix } from './qr';
import type { ImageLayer, Layer, MosaicLayer, QrLayer, ShapeLayer, StickerLayer, TemplateDoc, TextLayer } from './schema';
import { STICKER_LABEL_BOX, drawSticker } from './stickers';
import { interpolate } from './vars';

export interface Gradient {
  addColorStop(offset: number, color: string): void;
}

/**
 * 浏览器 CanvasRenderingContext2D 与服务端 @napi-rs/canvas 共有的最小接口。
 * 引擎只用这些方法，保证两端行为一致。
 */
export interface Ctx2D {
  font: string;
  fillStyle: unknown;
  strokeStyle: unknown;
  lineWidth: number;
  lineJoin: string;
  lineCap: string;
  globalAlpha: number;
  textAlign: string;
  textBaseline: string;
  shadowColor: string;
  shadowBlur: number;
  shadowOffsetX: number;
  shadowOffsetY: number;
  save(): void;
  restore(): void;
  translate(x: number, y: number): void;
  rotate(a: number): void;
  scale(x: number, y: number): void;
  beginPath(): void;
  moveTo(x: number, y: number): void;
  lineTo(x: number, y: number): void;
  arcTo(x1: number, y1: number, x2: number, y2: number, r: number): void;
  arc(x: number, y: number, r: number, a0: number, a1: number, ccw?: boolean): void;
  ellipse(x: number, y: number, rx: number, ry: number, rot: number, a0: number, a1: number): void;
  bezierCurveTo(a: number, b: number, c: number, d: number, e: number, f: number): void;
  quadraticCurveTo(a: number, b: number, c: number, d: number): void;
  closePath(): void;
  fill(): void;
  stroke(): void;
  clip(): void;
  fillRect(x: number, y: number, w: number, h: number): void;
  strokeRect(x: number, y: number, w: number, h: number): void;
  setLineDash(d: number[]): void;
  createLinearGradient(x0: number, y0: number, x1: number, y1: number): Gradient;
  measureText(s: string): { width: number };
  fillText(s: string, x: number, y: number): void;
  strokeText(s: string, x: number, y: number): void;
  drawImage(img: any, x: number, y: number, w: number, h: number): void;
}

export interface SceneImage {
  img: unknown;
  width: number;
  height: number;
}

export interface Scene {
  doc: TemplateDoc;
  values: Record<string, string>;
  /** 图层 ID → 已加载图片 */
  images: Record<string, SceneImage | undefined>;
  /** 实际画布像素尺寸 */
  width: number;
  height: number;
  /** 实际视频时长（秒） */
  duration: number;
}

export interface TextLayout {
  lines: string[];
  fontPx: number;
  lineHeightPx: number;
  maxWidth: number;
  textWidth: number;
  scale: number;
  truncated: boolean;
}

/** 字身框中心相对 alphabetic 基线的高度（以字号为单位），思源黑体 / 宋体相同 */
export const EM_CENTER = 0.38;

export function fontString(l: Pick<TextLayer, 'font'>, px: number): string {
  // 缺字时两端统一回退到思源黑体，避免各自用不同的系统字体
  const fallback = l.font.family === 'Noto Sans SC' ? '' : ', "Noto Sans SC"';
  return `${l.font.weight} ${px.toFixed(2)}px "${l.font.family}"${fallback}`;
}

function chars(s: string): string[] {
  return Array.from(s);
}

function ellipsize(ctx: Ctx2D, line: string, maxW: number): string {
  if (ctx.measureText(line).width <= maxW) return line;
  const cs = chars(line);
  let lo = 0;
  let hi = cs.length;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (ctx.measureText(cs.slice(0, mid).join('') + '…').width <= maxW) lo = mid;
    else hi = mid - 1;
  }
  return cs.slice(0, lo).join('') + '…';
}

/** 按字符贪心折行，拉丁单词尽量不拆开 */
function wrapParagraph(ctx: Ctx2D, para: string, maxW: number): string[] {
  const cs = chars(para);
  const lines: string[] = [];
  let cur = '';
  let lastSpace = -1;
  for (let i = 0; i < cs.length; i++) {
    const c = cs[i];
    const next = cur + c;
    if (cur !== '' && ctx.measureText(next).width > maxW) {
      const curChars = chars(cur);
      if (lastSpace > 0 && /\S/.test(c)) {
        lines.push(curChars.slice(0, lastSpace).join('').trimEnd());
        cur = curChars.slice(lastSpace + 1).join('') + c;
      } else {
        lines.push(cur.trimEnd());
        cur = c === ' ' ? '' : c;
      }
      lastSpace = -1;
    } else {
      cur = next;
    }
    if (c === ' ') lastSpace = chars(cur).length - 1;
  }
  lines.push(cur);
  return lines;
}

function widest(ctx: Ctx2D, lines: string[]): number {
  let m = 0;
  for (const l of lines) m = Math.max(m, ctx.measureText(l).width);
  return m;
}

/** 文字排版：shrink 先缩字号再省略；ellipsis 直接省略；wrap 折行，超出行数再缩字号，最后截断 */
export function layoutText(ctx: Ctx2D, l: TextLayer, text: string, W: number, H: number): TextLayout {
  const basePx = l.font.size * H;
  const maxW = l.w * W;
  const paras = text.split('\n');
  let scale = 1;
  let truncated = false;
  let lines: string[];

  const setFont = (s: number) => {
    ctx.font = fontString(l, basePx * s);
  };

  if (l.overflow === 'wrap') {
    const steps = [1, 0.9, 0.8, 0.7, 0.6, 0.5, 0.4, 0.3].filter((s) => s >= l.min_scale - 1e-9);
    lines = [];
    for (const s of steps) {
      scale = s;
      setFont(s);
      lines = paras.flatMap((p) => wrapParagraph(ctx, p, maxW));
      if (lines.length <= l.max_lines) break;
    }
    if (lines.length > l.max_lines) {
      lines = lines.slice(0, l.max_lines);
      lines[lines.length - 1] = ellipsize(ctx, lines[lines.length - 1] + '…', maxW);
      truncated = true;
    }
  } else {
    setFont(1);
    lines = paras;
    let w = widest(ctx, lines);
    if (l.overflow === 'shrink' && w > maxW) {
      scale = Math.max(l.min_scale, maxW / w);
      setFont(scale);
      w = widest(ctx, lines);
      let guard = 0;
      while (w > maxW && scale > l.min_scale && guard++ < 20) {
        scale = Math.max(l.min_scale, scale * 0.98);
        setFont(scale);
        w = widest(ctx, lines);
      }
    }
    if (widest(ctx, lines) > maxW) {
      lines = lines.map((ln) => ellipsize(ctx, ln, maxW));
      truncated = true;
    }
  }
  const fontPx = basePx * scale;
  return {
    lines,
    fontPx,
    lineHeightPx: fontPx * l.font.line_height,
    maxWidth: maxW,
    textWidth: widest(ctx, lines),
    scale,
    truncated,
  };
}

function roundRectPath(ctx: Ctx2D, x: number, y: number, w: number, h: number, r: number) {
  const rr = Math.max(0, Math.min(r, w / 2, h / 2));
  ctx.beginPath();
  ctx.moveTo(x + rr, y);
  ctx.lineTo(x + w - rr, y);
  ctx.arcTo(x + w, y, x + w, y + rr, rr);
  ctx.lineTo(x + w, y + h - rr);
  ctx.arcTo(x + w, y + h, x + w - rr, y + h, rr);
  ctx.lineTo(x + rr, y + h);
  ctx.arcTo(x, y + h, x, y + h - rr, rr);
  ctx.lineTo(x, y + rr);
  ctx.arcTo(x, y, x + rr, y, rr);
  ctx.closePath();
}

export interface LayerBox {
  x: number;
  y: number;
  w: number;
  h: number;
}

export interface FrameInfo {
  boxes: Record<string, LayerBox>;
  layouts: Record<string, TextLayout>;
}

export interface DrawOptions {
  /** 编辑器里图片缺失时画占位框，并画出打码区域的轮廓 */
  placeholder?: boolean;
}

interface Size {
  w: number;
  h: number;
  /** 内容中心相对锚点的水平偏移 */
  ox: number;
}

function drawText(ctx: Ctx2D, l: TextLayer, scene: Scene, st: AnimState, info: FrameInfo, snap: boolean): Size {
  const text = countText(interpolate(l.text, scene.values), st.count);
  const lay = layoutText(ctx, l, text, scene.width, scene.height);
  info.layouts[l.id] = lay;
  const { fontPx, lineHeightPx, maxWidth } = lay;
  ctx.font = fontString(l, fontPx);
  const totalH = lineHeightPx * lay.lines.length;
  const anchorX = l.font.align === 'left' ? -maxWidth / 2 : l.font.align === 'right' ? maxWidth / 2 : 0;
  // 对齐由引擎自己算（统一用 left 绘制），静止时起点对齐到整数像素：
  // 两个渲染器对小数坐标的取整规则不同，交给它们会产生 1px 偏差
  ctx.textAlign = 'left';
  const px = (v: number) => (snap ? Math.round(v) : v);
  // 不用 'middle'：浏览器与服务端 Skia 对它的计算不同（实测相差约 5px）。
  // 统一用字体自身的 alphabetic 基线，按思源字体字身框（基线上 0.88em、下 0.12em）求中心。
  ctx.textBaseline = 'alphabetic';
  const baselineShift = fontPx * EM_CENTER;

  // 底色块按实际文字宽度包裹
  const tw = lay.textWidth;
  const left = l.font.align === 'left' ? anchorX : l.font.align === 'right' ? anchorX - tw : -tw / 2;
  const pad = l.bg.enabled ? l.bg.padding * fontPx : 0;
  const boxW = tw + pad * 2;
  const boxH = totalH + pad * 2;
  if (l.bg.enabled) {
    ctx.fillStyle = l.bg.color;
    roundRectPath(ctx, left - pad, -totalH / 2 - pad, boxW, boxH, l.bg.radius * fontPx);
    ctx.fill();
  }

  // 打字机：按总字符数比例逐字显示
  let budget = Infinity;
  if (st.reveal < 1) {
    const total = lay.lines.reduce((n, ln) => n + chars(ln).length, 0);
    budget = Math.ceil(total * st.reveal);
  }
  lay.lines.forEach((ln, i) => {
    let s = ln;
    if (budget !== Infinity) {
      const cs = chars(ln);
      s = cs.slice(0, Math.max(0, budget)).join('');
      budget -= cs.length;
    }
    if (!s) return;
    const y = px(-totalH / 2 + lineHeightPx * (i + 0.5) + baselineShift);
    // 按整行宽度定位，打字机逐字出现时已显示的字不会左右移动
    const lw = ctx.measureText(ln).width;
    const x = px(l.font.align === 'center' ? anchorX - lw / 2 : l.font.align === 'right' ? anchorX - lw : anchorX);
    if (l.stroke.enabled && l.stroke.width > 0) {
      ctx.lineJoin = 'round';
      ctx.lineWidth = l.stroke.width * fontPx * 2;
      ctx.strokeStyle = l.stroke.color;
      ctx.strokeText(s, x, y);
    }
    if (l.shadow.enabled) {
      // 不用 canvas 自带的 shadow*：服务端 @napi-rs/canvas 会把当前平移再叠加一次到阴影偏移上，
      // 阴影跑到画面另一侧。改为在偏移位置按两圈采样叠画半透明文字，两端绘制指令完全一致。
      const base = ctx.globalAlpha;
      const ox = x + fontPx * 0.04;
      const oy = y + fontPx * 0.06;
      const blur = fontPx * 0.09;
      ctx.fillStyle = l.shadow.color;
      ctx.globalAlpha = base * 0.16;
      ctx.fillText(s, ox, oy);
      for (const [rad, n] of [[blur * 0.5, 6], [blur, 10]] as const) {
        for (let k = 0; k < n; k++) {
          const a = (k / n) * Math.PI * 2;
          ctx.fillText(s, ox + Math.cos(a) * rad, oy + Math.sin(a) * rad);
        }
      }
      ctx.globalAlpha = base;
    }
    ctx.fillStyle = l.font.color;
    ctx.fillText(s, x, y);
  });
  return { w: l.bg.enabled ? boxW : Math.max(tw, fontPx * 0.5), h: l.bg.enabled ? boxH : totalH, ox: left + tw / 2 };
}

function placeholderBox(ctx: Ctx2D, w: number, h: number, label: string) {
  ctx.fillStyle = 'rgba(240,166,58,0.18)';
  ctx.fillRect(-w / 2, -h / 2, w, h);
  ctx.fillStyle = '#f0a63a';
  const fs = Math.max(10, Math.min(w, h) * 0.12);
  ctx.font = `600 ${fs.toFixed(1)}px "Noto Sans SC"`;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'alphabetic';
  ctx.fillText(label, 0, fs * EM_CENTER);
}

function drawImageLayer(ctx: Ctx2D, l: ImageLayer, scene: Scene, opts: DrawOptions): Size | null {
  const dw = l.w * scene.width;
  const im = scene.images[l.id];
  if (!im) {
    if (!opts.placeholder) return null;
    placeholderBox(ctx, dw, dw, l.src || '未设置图片');
    return { w: dw, h: dw, ox: 0 };
  }
  const dh = (dw * im.height) / Math.max(1, im.width);
  if (l.radius > 0) {
    ctx.save();
    roundRectPath(ctx, -dw / 2, -dh / 2, dw, dh, l.radius * Math.min(dw, dh));
    ctx.clip();
    ctx.drawImage(im.img, -dw / 2, -dh / 2, dw, dh);
    ctx.restore();
  } else {
    ctx.drawImage(im.img, -dw / 2, -dh / 2, dw, dh);
  }
  return { w: dw, h: dh, ox: 0 };
}

function drawShape(ctx: Ctx2D, l: ShapeLayer, scene: Scene, snap: boolean): Size {
  let w = l.w * scene.width;
  let h = l.h * scene.height;
  if (snap) {
    w = Math.max(1, Math.round(w));
    h = Math.max(1, Math.round(h));
  }
  // 静止时左上角对齐整数像素，边缘清晰且两端一致
  const x0 = snap ? -Math.floor(w / 2) : -w / 2;
  const y0 = snap ? -Math.floor(h / 2) : -h / 2;
  const path = () => {
    if (l.shape === 'ellipse') {
      ctx.beginPath();
      ctx.ellipse(x0 + w / 2, y0 + h / 2, w / 2, h / 2, 0, 0, Math.PI * 2);
      ctx.closePath();
    } else roundRectPath(ctx, x0, y0, w, h, l.radius * Math.min(w, h));
  };
  if (l.fill.enabled) {
    if (l.fill.color2) {
      const a = (l.fill.angle * Math.PI) / 180;
      const c = Math.cos(a);
      const s = Math.sin(a);
      const half = Math.abs((w / 2) * c) + Math.abs((h / 2) * s);
      const cx = x0 + w / 2;
      const cy = y0 + h / 2;
      const g = ctx.createLinearGradient(cx - half * c, cy - half * s, cx + half * c, cy + half * s);
      g.addColorStop(0, l.fill.color);
      g.addColorStop(1, l.fill.color2);
      ctx.fillStyle = g;
    } else ctx.fillStyle = l.fill.color;
    path();
    ctx.fill();
  }
  if (l.stroke.enabled && l.stroke.width > 0) {
    const sw = Math.max(1, l.stroke.width * scene.height);
    ctx.lineWidth = sw;
    ctx.lineJoin = 'round';
    ctx.strokeStyle = l.stroke.color;
    path();
    ctx.stroke();
  }
  return { w, h, ox: x0 + w / 2 };
}

function fitLabel(ctx: Ctx2D, text: string, basePx: number, maxW: number): number {
  let px = basePx;
  ctx.font = `700 ${px.toFixed(2)}px "Noto Sans SC"`;
  const w = ctx.measureText(text).width;
  if (w > maxW && w > 0) {
    px = Math.max(basePx * 0.35, (basePx * maxW) / w);
    ctx.font = `700 ${px.toFixed(2)}px "Noto Sans SC"`;
  }
  return px;
}

function drawStickerLayer(ctx: Ctx2D, l: StickerLayer, scene: Scene, snap: boolean): Size {
  const s = l.w * scene.width;
  drawSticker(ctx, l.sticker, s, l.color, l.color2);
  const label = interpolate(l.label, scene.values).replace(/\n/g, ' ');
  if (label) {
    const box = STICKER_LABEL_BOX[l.sticker];
    const px = fitLabel(ctx, label, box.size * s, box.w * s);
    const tw = ctx.measureText(label).width;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'alphabetic';
    ctx.fillStyle = l.label_color;
    const r = (v: number) => (snap ? Math.round(v) : v);
    ctx.fillText(label, r(-tw / 2), r(box.y * s + px * EM_CENTER));
  }
  return { w: s, h: s, ox: 0 };
}

function drawQr(ctx: Ctx2D, l: QrLayer, scene: Scene, opts: DrawOptions, snap: boolean): Size | null {
  const S = l.w * scene.width;
  const content = interpolate(l.content, scene.values);
  const m = qrMatrix(content, l.ecl);
  if (!m) {
    if (!opts.placeholder) return null;
    placeholderBox(ctx, S, S, content ? '内容过长' : '二维码内容为空');
    return { w: S, h: S, ox: 0 };
  }
  const total = m.size + l.margin * 2;
  // 静止时模块边长取整，避免相邻方块之间出现抗锯齿缝隙
  const cell = snap ? Math.max(1, Math.floor(S / total)) : S / total;
  const side = cell * total;
  const x0 = snap ? -Math.floor(side / 2) : -side / 2;
  const y0 = x0;
  ctx.fillStyle = l.bg;
  ctx.fillRect(x0, y0, side, side);
  ctx.fillStyle = l.fg;
  const off = l.margin * cell;
  for (let r = 0; r < m.size; r++) {
    let c = 0;
    while (c < m.size) {
      if (!m.dark[r * m.size + c]) {
        c++;
        continue;
      }
      let e = c;
      while (e < m.size && m.dark[r * m.size + e]) e++;
      ctx.fillRect(x0 + off + c * cell, y0 + off + r * cell, (e - c) * cell, cell);
      c = e;
    }
  }
  return { w: side, h: side, ox: x0 + side / 2 };
}

/** 打码强度换算为像素参数（编辑器预览与 FFmpeg 共用） */
export function mosaicParams(l: MosaicLayer, H: number): { sigma: number; block: number } {
  const k = l.strength / 100;
  return { sigma: Math.max(1, k * 0.04 * H), block: Math.max(2, Math.round(k * 0.06 * H)) };
}

export interface MosaicRegion {
  id: string;
  start: number;
  end: number;
  x: number;
  y: number;
  w: number;
  h: number;
  mode: 'blur' | 'pixelate';
  sigma: number;
  block: number;
}

/** 打码区域的像素矩形（偶数对齐，限制在画面内） */
export function mosaicRegions(scene: Scene): MosaicRegion[] {
  const out: MosaicRegion[] = [];
  const W = scene.width;
  const H = scene.height;
  const even = (v: number) => Math.max(0, Math.round(v / 2) * 2);
  for (const l of scene.doc.layers) {
    if (l.type !== 'mosaic') continue;
    const win = layerWindow(scene, l);
    if (!win) continue;
    const x = Math.min(even((l.x - l.w / 2) * W), W - 2);
    const y = Math.min(even((l.y - l.h / 2) * H), H - 2);
    const w = Math.max(2, Math.min(even(l.w * W), W - x));
    const h = Math.max(2, Math.min(even(l.h * H), H - y));
    const p = mosaicParams(l, H);
    out.push({ id: l.id, start: win.start, end: win.end, x, y, w: w - (w % 2), h: h - (h % 2), mode: l.mode, ...p });
  }
  return out;
}

function drawMosaicOutline(ctx: Ctx2D, l: MosaicLayer, scene: Scene): Size {
  const w = l.w * scene.width;
  const h = l.h * scene.height;
  ctx.save();
  ctx.setLineDash([10, 6]);
  ctx.lineWidth = 2;
  ctx.strokeStyle = 'rgba(255,255,255,0.85)';
  ctx.strokeRect(-w / 2, -h / 2, w, h);
  ctx.restore();
  ctx.fillStyle = 'rgba(255,255,255,0.9)';
  const fs = Math.max(11, Math.min(18, h * 0.15));
  ctx.font = `600 ${fs.toFixed(1)}px "Noto Sans SC"`;
  ctx.textAlign = 'left';
  ctx.textBaseline = 'alphabetic';
  ctx.fillText(l.mode === 'blur' ? '模糊' : '马赛克', -w / 2 + 6, -h / 2 + fs + 4);
  return { w, h, ox: 0 };
}

export function layerWindow(scene: Scene, l: Layer): Window | null {
  return resolveWindow(l, scene.duration, scene.doc.canvas.ref_duration);
}

/** 画一帧叠加层（不含底片和打码）。调用方负责先清空或先画视频帧。 */
export function drawFrame(ctx: Ctx2D, scene: Scene, t: number, opts: DrawOptions = {}): FrameInfo {
  const info: FrameInfo = { boxes: {}, layouts: {} };
  const W = scene.width;
  const H = scene.height;
  for (const l of scene.doc.layers) {
    const win = layerWindow(scene, l);
    if (!win) continue;
    const st = animState(l, t, win);
    if (!st) continue;
    const rot = l.rotation + st.rot;
    const snap = !rot && st.scale === 1;
    const cx = snap ? Math.round((l.x + st.dx) * W) : (l.x + st.dx) * W;
    const cy = snap ? Math.round((l.y + st.dy) * H) : (l.y + st.dy) * H;
    ctx.save();
    ctx.globalAlpha = Math.max(0, Math.min(1, l.opacity * st.alpha));
    ctx.translate(cx, cy);
    if (rot && l.type !== 'mosaic') ctx.rotate((rot * Math.PI) / 180);
    if (st.scale !== 1) ctx.scale(st.scale, st.scale);
    let size: Size | null = null;
    switch (l.type) {
      case 'text': size = drawText(ctx, l, scene, st, info, snap); break;
      case 'image': size = drawImageLayer(ctx, l, scene, opts); break;
      case 'shape': size = drawShape(ctx, l, scene, snap); break;
      case 'sticker': size = drawStickerLayer(ctx, l, scene, snap); break;
      case 'qrcode': size = drawQr(ctx, l, scene, opts, snap); break;
      case 'mosaic':
        // 打码由底片处理（服务端 FFmpeg / 编辑器预先处理画面），这里只在编辑器里画轮廓
        size = opts.placeholder ? drawMosaicOutline(ctx, l, scene) : { w: l.w * W, h: l.h * H, ox: 0 };
        break;
    }
    ctx.restore();
    if (size) {
      const w = size.w * st.scale;
      const h = size.h * st.scale;
      // 文字左/右对齐时，内容中心不在锚点上（命中框忽略旋转，编辑器够用）
      info.boxes[l.id] = { x: cx + size.ox * st.scale - w / 2, y: cy - h / 2, w, h };
    }
  }
  return info;
}

/**
 * 帧复用键：没有任何图层在动画中时，相同的“可见图层集合”画出来的帧完全一样，
 * 服务端可直接复用上一帧像素。返回 null 表示必须重画。
 */
export function frameKey(scene: Scene, t: number): string | null {
  const visible: string[] = [];
  for (const l of scene.doc.layers) {
    if (l.type === 'mosaic') continue;
    const win = layerWindow(scene, l);
    if (!win || t < win.start || t >= win.end) continue;
    if (isAnimating(win, t, l)) return null;
    visible.push(l.id);
  }
  return visible.join('|');
}

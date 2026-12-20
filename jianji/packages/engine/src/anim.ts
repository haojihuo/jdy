import type { EnterType, ExitType, Layer } from './schema';

export interface Window {
  start: number;
  end: number;
  enterDur: number;
  exitDur: number;
}

/** 模板时间换算到实际视频时间（anchor=end 表示相对片尾）；完全落在外面返回 null */
export function resolveTiming(time: { in: number; out: number; anchor: 'start' | 'end' }, duration: number, refDuration: number): { start: number; end: number } | null {
  let s = time.in;
  let e = time.out;
  if (time.anchor === 'end') {
    s = duration - (refDuration - s);
    e = duration - (refDuration - e);
  }
  s = Math.max(0, s);
  e = Math.min(duration, e);
  if (e - s < 1e-3) return null;
  return { start: s, end: e };
}

/**
 * 把模板时间换算成实际视频上的时间。
 * anchor=end 表示相对片尾：在示例视频里距结尾多少秒，在实际视频里也距结尾多少秒。
 * 超出视频时长的部分被裁掉；完全落在外面返回 null。
 */
export function resolveWindow(layer: Layer, duration: number, refDuration: number): Window | null {
  const r = resolveTiming(layer.time, duration, refDuration);
  if (!r) return null;
  const { start: s, end: e } = r;
  // 打码区域没有进入 / 退出动画
  const animated = layer.type !== 'mosaic';
  let enterDur = !animated || layer.enter.type === 'none' ? 0 : layer.enter.dur;
  let exitDur = !animated || layer.exit.type === 'none' ? 0 : layer.exit.dur;
  const len = e - s;
  if (enterDur + exitDur > len) {
    const k = len / (enterDur + exitDur);
    enterDur *= k;
    exitDur *= k;
  }
  return { start: s, end: e, enterDur, exitDur };
}

export interface AnimState {
  alpha: number;
  /** 偏移，单位是画布宽 / 高的比例 */
  dx: number;
  dy: number;
  scale: number;
  /** 额外旋转（度），来自循环动画 */
  rot: number;
  /** 打字机效果显示比例 */
  reveal: number;
  /** 数字滚动进度 0~1 */
  count: number;
}

export const easeOutCubic = (p: number) => 1 - Math.pow(1 - p, 3);
/** 回弹：略微超过 1 再回落 */
export const easeOutBack = (p: number) => {
  const c1 = 1.70158;
  const c3 = c1 + 1;
  return 1 + c3 * Math.pow(p - 1, 3) + c1 * Math.pow(p - 1, 2);
};
const clamp01 = (v: number) => (v < 0 ? 0 : v > 1 ? 1 : v);

const DIST_Y = 0.08;
const DIST_X = 0.12;

/** raw 为线性进度 0→1 */
function applyEnter(type: EnterType, raw: number, s: AnimState) {
  const p = easeOutCubic(raw);
  const q = 1 - p;
  switch (type) {
    case 'fade': s.alpha *= p; break;
    case 'slide_up': s.dy += q * DIST_Y; s.alpha *= p; break;
    case 'slide_down': s.dy -= q * DIST_Y; s.alpha *= p; break;
    case 'slide_left': s.dx += q * DIST_X; s.alpha *= p; break;
    case 'slide_right': s.dx -= q * DIST_X; s.alpha *= p; break;
    case 'zoom': s.scale *= 0.5 + 0.5 * p; s.alpha *= p; break;
    case 'pop': s.scale *= Math.max(0.001, easeOutBack(raw)); s.alpha *= clamp01(raw * 4); break;
    case 'typewriter': s.reveal = p; break;
    case 'count_up': s.count = p; break;
    case 'none': break;
  }
}

/** raw 从 1（刚开始退出）走到 0（完全消失） */
function applyExit(type: ExitType, raw: number, s: AnimState) {
  const p = easeOutCubic(raw);
  const q = 1 - p;
  switch (type) {
    case 'fade': s.alpha *= p; break;
    case 'slide_up': s.dy -= q * DIST_Y; s.alpha *= p; break;
    case 'slide_down': s.dy += q * DIST_Y; s.alpha *= p; break;
    case 'slide_left': s.dx -= q * DIST_X; s.alpha *= p; break;
    case 'slide_right': s.dx += q * DIST_X; s.alpha *= p; break;
    case 'zoom': s.scale *= 0.5 + 0.5 * p; s.alpha *= p; break;
    case 'pop': s.scale *= Math.max(0.001, easeOutBack(raw)); s.alpha *= clamp01(raw * 4); break;
    case 'none': break;
  }
}

const TAU = Math.PI * 2;

/** 循环动画：以图层出现时刻为相位起点，两端结果一致 */
function applyLoop(layer: Layer, tau: number, s: AnimState) {
  const f = layer.loop.speed;
  switch (layer.loop.type) {
    case 'pulse': s.scale *= 1 + 0.06 * Math.sin(TAU * f * tau); break;
    case 'blink': s.alpha *= Math.sin(TAU * f * tau + Math.PI / 2) >= -0.2 ? 1 : 0.15; break;
    case 'shake': s.rot += 5 * Math.sin(TAU * f * 2 * tau); break;
    case 'float': s.dy += 0.012 * Math.sin(TAU * f * 0.5 * tau); break;
    case 'spin': s.rot += ((180 * f * tau) % 360); break;
    case 'breathe': s.alpha *= 0.65 + 0.35 * (0.5 + 0.5 * Math.cos(TAU * f * 0.5 * tau)); break;
    case 'none': break;
  }
}

/** t 时刻的动画状态；不在显示区间内返回 null（区间左闭右开，按帧采样时出点那一帧不显示） */
export function animState(layer: Layer, t: number, w: Window): AnimState | null {
  if (t < w.start || t >= w.end) return null;
  const s: AnimState = { alpha: 1, dx: 0, dy: 0, scale: 1, rot: 0, reveal: 1, count: 1 };
  if (w.enterDur > 0) applyEnter(layer.enter.type, clamp01((t - w.start) / w.enterDur), s);
  if (w.exitDur > 0) applyExit(layer.exit.type, clamp01((w.end - t) / w.exitDur), s);
  if (layer.type !== 'mosaic') applyLoop(layer, t - w.start, s);
  return s;
}

/** t 时刻图层是否处于动画中（用于服务端判断能否复用上一帧） */
export function isAnimating(w: Window, t: number, layer?: Layer): boolean {
  if (t < w.start || t >= w.end) return false;
  if (layer && layer.type !== 'mosaic' && layer.loop.type !== 'none') return true;
  return (w.enterDur > 0 && t < w.start + w.enterDur) || (w.exitDur > 0 && t >= w.end - w.exitDur);
}

/**
 * 数字滚动：把文本里的每个数字按进度从 0 增长到目标值，保留原有小数位和千分位逗号。
 * 例如 "已服务 12,800 位学员" 在进度 0.5 时显示 "已服务 6,400 位学员"。
 */
export function countText(text: string, p: number): string {
  if (p >= 1) return text;
  return text.replace(/\d[\d,]*(?:\.\d+)?/g, (m) => {
    const commas = m.includes(',');
    const plain = m.replace(/,/g, '');
    const dec = plain.includes('.') ? plain.split('.')[1].length : 0;
    const target = Number(plain);
    if (!Number.isFinite(target)) return m;
    let s = (target * p).toFixed(dec);
    if (commas) {
      const [i, d] = s.split('.');
      s = i.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (d !== undefined ? `.${d}` : '');
    }
    return s;
  });
}

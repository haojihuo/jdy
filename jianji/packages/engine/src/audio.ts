import { resolveTiming } from './anim';
import type { Scene } from './draw';
import { layerWindow } from './draw';
import { resolveSrc } from './vars';

/** 一段要混进成片的声音（时间为实际视频时间，秒） */
export interface AudioClip {
  id: string;
  kind: 'track' | 'sfx';
  /** 解析后的来源：URL / asset:ID / lib:ID */
  src: string;
  start: number;
  /** 最晚结束时间；不循环时还受音频本身长度限制 */
  end: number;
  offset: number;
  volume: number;
  fadeIn: number;
  fadeOut: number;
  loop: boolean;
  duck: boolean;
}

/** 音效最长播放时间：只是上限，实际按音效本身长度 */
const SFX_MAX = 30;

/** 编辑器预览与服务端混音共用：列出所有音频轨和图层音效 */
export function audioClips(scene: Scene): AudioClip[] {
  const out: AudioClip[] = [];
  const { doc, values, duration } = scene;
  for (const a of doc.audio.tracks) {
    const src = resolveSrc(a.src, values);
    if (!src) continue;
    const w = resolveTiming(a.time, duration, doc.canvas.ref_duration);
    if (!w) continue;
    // 锚定片尾且出片视频比示例短时，开头会被截掉：从对应位置继续播放，保证与片尾对齐
    const rawStart = a.time.anchor === 'end' ? duration - (doc.canvas.ref_duration - a.time.in) : a.time.in;
    const skipped = Math.max(0, w.start - rawStart);
    out.push({
      id: a.id, kind: 'track', src, start: w.start, end: w.end, offset: a.offset + skipped,
      volume: a.volume, fadeIn: a.fade_in, fadeOut: a.fade_out, loop: a.loop, duck: a.duck,
    });
  }
  for (const l of doc.layers) {
    if (!l.sfx) continue;
    const src = resolveSrc(l.sfx.src, values);
    if (!src) continue;
    const w = layerWindow(scene, l);
    if (!w) continue;
    out.push({
      id: `${l.id}:sfx`, kind: 'sfx', src, start: w.start, end: Math.min(duration, w.start + SFX_MAX), offset: 0,
      volume: l.sfx.volume, fadeIn: 0, fadeOut: 0, loop: false, duck: false,
    });
  }
  return out;
}

/** t 时刻（相对片段开始的秒数 local）的淡入淡出增益 */
export function clipGain(c: AudioClip, t: number, playEnd: number): number {
  if (t < c.start || t >= playEnd) return 0;
  let g = c.volume;
  if (c.fadeIn > 0) g *= Math.min(1, (t - c.start) / c.fadeIn);
  if (c.fadeOut > 0) g *= Math.min(1, (playEnd - t) / c.fadeOut);
  return Math.max(0, g);
}

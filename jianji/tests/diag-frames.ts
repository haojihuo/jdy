/** 诊断：统计一个模板在 1080p 30 秒里有多少帧必须重画、每帧绘制耗时 */
import { createCanvas } from '@napi-rs/canvas';
import { drawFrame, frameKey, parseTemplate } from '../packages/engine/src';
import { promoDoc } from './lib';

const raw = promoDoc();
raw.canvas.ref_duration = 30;
raw.layers.forEach((l: any) => (l.time.out = Math.min(30, l.time.out + 20)));
const p = parseTemplate(raw);
if (!p.ok) throw new Error(JSON.stringify(p.issues));
const W = 1920, H = 1080, fps = 30, frames = 900;
const scene = { doc: p.doc, values: { title: '1080p 基准测试', price: '99' }, images: {}, width: W, height: H, duration: 30 };
const c = createCanvas(W, H);
const g = c.getContext('2d') as any;
let redraw = 0, reuse = 0, empty = 0, prev: string | null = '\u0000';
let drawMs = 0, readMs = 0;
for (let i = 0; i < frames; i++) {
  const k = frameKey(scene, i / fps);
  if (k === '') empty++;
  else if (k !== null && k === prev) reuse++;
  else {
    redraw++;
    let t0 = performance.now();
    g.clearRect(0, 0, W, H);
    drawFrame(g, scene, i / fps);
    drawMs += performance.now() - t0;
    t0 = performance.now();
    g.getImageData(0, 0, W, H);
    readMs += performance.now() - t0;
  }
  prev = k;
}
console.log(JSON.stringify({ redraw, reuse, empty, draw_ms_per_frame: +(drawMs / redraw).toFixed(1), getImageData_ms_per_frame: +(readMs / redraw).toFixed(1), total_draw_s: +((drawMs + readMs) / 1000).toFixed(1) }));

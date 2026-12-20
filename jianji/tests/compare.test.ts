/**
 * 预览一致性：比对编辑器画布截图与服务端成片同一时刻的帧。
 * 成片经过 H.264 + yuv420p 压缩，字边必然有损失。为了区分“渲染不一致”和“压缩损失”，
 * 把编辑器截图用同样的参数编码一次作为基准线：成片与预览的差异应接近这条基准线。
 */
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { createCanvas, loadImage } from '@napi-rs/canvas';
import { OUT, assert, metrics, run, test } from './lib';

const W = 1280;
const H = 720;

function stats(ed: Uint8ClampedArray | Buffer, edStride: number, other: Buffer) {
  let sum = 0;
  let ink = 0;
  let inkBad = 0;
  for (let i = 0; i < W * H; i++) {
    const e0 = ed[i * edStride];
    const e1 = ed[i * edStride + 1];
    const e2 = ed[i * edStride + 2];
    const s0 = other[i * 3];
    const s1 = other[i * 3 + 1];
    const s2 = other[i * 3 + 2];
    const d = Math.max(Math.abs(e0 - s0), Math.abs(e1 - s1), Math.abs(e2 - s2));
    sum += (Math.abs(e0 - s0) + Math.abs(e1 - s1) + Math.abs(e2 - s2)) / 3;
    if (Math.max(e0, e1, e2, s0, s1, s2) > 40) {
      ink++;
      if (d > 64) inkBad++;
    }
  }
  return { mean: sum / (W * H), ink, inkBadPct: ink ? (inkBad / ink) * 100 : 0 };
}

function bestShift(ed: Uint8ClampedArray, server: Buffer, x0 = 280, x1 = 1000, y0 = 250, y1 = 560) {
  let best = { dx: 0, dy: 0, d: Infinity };
  let zero = Infinity;
  for (let dy = -4; dy <= 4; dy++)
    for (let dx = -4; dx <= 4; dx++) {
      let s = 0;
      for (let y = y0; y < y1; y += 2)
        for (let x = x0; x < x1; x += 2) {
          const ei = ((y + dy) * W + (x + dx)) * 4;
          const si = (y * W + x) * 3;
          s += Math.abs(ed[ei] - server[si]) + Math.abs(ed[ei + 1] - server[si + 1]) + Math.abs(ed[ei + 2] - server[si + 2]);
        }
      if (s < best.d) best = { dx, dy, d: s };
      if (dx === 0 && dy === 0) zero = s;
    }
  // zeroRatio：不平移时的误差 / 最优平移误差。≈1 说明本来就对齐；渐变、规则图案上最优平移不唯一，看这个比值更可靠
  return { dx: best.dx, dy: best.dy, zeroRatio: +(zero / Math.max(1, best.d)).toFixed(3) };
}

test('编辑器预览与服务端成片像素一致（扣除视频压缩损失）', async () => {
  const dir = path.join(OUT, 'functional');
  const editorPng = path.join(dir, 'consistency-editor.png');
  assert(fs.existsSync(editorPng), '缺少编辑器截图（先跑 ui 套件）');
  const server = fs.readFileSync(path.join(dir, 'consistency-server.rgb'));
  const img = await loadImage(fs.readFileSync(editorPng));
  assert(img.width === W && img.height === H, `截图尺寸 ${img.width}x${img.height}`);
  const c = createCanvas(W, H);
  const g = c.getContext('2d');
  g.drawImage(img, 0, 0);
  const ed = g.getImageData(0, 0, W, H).data;

  // 基准线：编辑器截图按出片同样参数（libx264 crf 22 yuv420p）编码再解码
  const enc = path.join(dir, 'consistency-editor-encoded.mp4');
  let r = spawnSync('ffmpeg', ['-v', 'error', '-y', '-loop', '1', '-i', editorPng, '-t', '1', '-r', '25', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '22', '-pix_fmt', 'yuv420p', enc]);
  assert(r.status === 0, `基准编码失败 ${r.stderr}`);
  r = spawnSync('ffmpeg', ['-v', 'error', '-i', enc, '-frames:v', '1', '-f', 'rawvideo', '-pix_fmt', 'rgb24', 'pipe:1'], { maxBuffer: 64 << 20 });
  const baselineFrame = r.stdout;

  const actual = stats(ed, 4, server);
  const baseline = stats(ed, 4, baselineFrame);
  const shift = bestShift(ed, server);
  metrics.consistency = {
    preview_vs_render: { mean_abs_diff: +actual.mean.toFixed(2), text_pixels_diff_gt64_pct: +actual.inkBadPct.toFixed(2) },
    compression_only_baseline: { mean_abs_diff: +baseline.mean.toFixed(2), text_pixels_diff_gt64_pct: +baseline.inkBadPct.toFixed(2) },
    text_pixels: actual.ink,
    best_shift_px: shift,
    title_left_shift: bestShift(ed, server, 290, 480, 280, 370),
    title_right_shift: bestShift(ed, server, 820, 990, 280, 370),
    serif_left_shift: bestShift(ed, server, 410, 560, 470, 540),
    serif_right_shift: bestShift(ed, server, 720, 870, 470, 540),
  };
  console.log('    ', JSON.stringify(metrics.consistency));
  assert(actual.ink > 5000, `画面里应有足够的文字像素，实际 ${actual.ink}`);
  // 判定标准（详见测试报告）：
  //  1. 垂直方向零偏移（基线算法已统一）
  //  2. 任一区域水平偏移 ≤ 2px：Linux 无头 Chromium 把每个字形宽度取整到整数像素，
  //     服务端 Skia 用小数宽度，长行累计约 0.4%，属于平台字体渲染差异
  //  3. 平均像素差 ≤ 2（0~255 量级，纯压缩损失约 0.2）
  const m = metrics.consistency as any;
  const regions = ['best_shift_px', 'title_left_shift', 'title_right_shift', 'serif_left_shift', 'serif_right_shift'];
  for (const k of regions) {
    assert(m[k].dy === 0, `${k} 垂直偏移 ${m[k].dy}px`);
    assert(Math.abs(m[k].dx) <= 2, `${k} 水平偏移 ${m[k].dx}px 超过 2px`);
  }
  assert(actual.mean <= 2, `平均差异 ${actual.mean.toFixed(2)} 超过 2`);
});

test('图形图层（形状 / 渐变 / 贴纸 / 二维码）编辑器预览与成片一致', async () => {
  const dir = path.join(OUT, 'functional');
  const editorPng = path.join(dir, 'consistency-gfx-editor.png');
  assert(fs.existsSync(editorPng), '缺少编辑器截图（先跑 features 与 ui 套件）');
  const server = fs.readFileSync(path.join(dir, 'consistency-gfx-server.rgb'));
  const img = await loadImage(fs.readFileSync(editorPng));
  const c = createCanvas(W, H);
  const g = c.getContext('2d');
  g.drawImage(img, 0, 0);
  const ed = g.getImageData(0, 0, W, H).data;
  const enc = path.join(dir, 'consistency-gfx-editor-encoded.mp4');
  let r = spawnSync('ffmpeg', ['-v', 'error', '-y', '-loop', '1', '-i', editorPng, '-t', '1', '-r', '25', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '22', '-pix_fmt', 'yuv420p', enc]);
  assert(r.status === 0, `基准编码失败 ${r.stderr}`);
  r = spawnSync('ffmpeg', ['-v', 'error', '-i', enc, '-frames:v', '1', '-f', 'rawvideo', '-pix_fmt', 'rgb24', 'pipe:1'], { maxBuffer: 64 << 20 });
  const actual = stats(ed, 4, server);
  const baseline = stats(ed, 4, r.stdout);
  const m = {
    preview_vs_render: { mean_abs_diff: +actual.mean.toFixed(2), ink_pixels_diff_gt64_pct: +actual.inkBadPct.toFixed(2) },
    compression_only_baseline: { mean_abs_diff: +baseline.mean.toFixed(2), ink_pixels_diff_gt64_pct: +baseline.inkBadPct.toFixed(2) },
    ink_pixels: actual.ink,
    // 字幕条内部是斜向渐变，两端渐变插值有细微色差，在内部测偏移不可靠；对齐看带描边的左右两端
    bar_left_shift: bestShift(ed, server, 160, 280, 545, 635),
    bar_right_shift: bestShift(ed, server, 1000, 1120, 545, 635),
    stickers_shift: bestShift(ed, server, 100, 900, 130, 300),
    qr_shift: bestShift(ed, server, 990, 1190, 140, 360),
  };
  metrics.consistency_gfx = m;
  console.log('    ', JSON.stringify(m));
  assert(actual.ink > 20000, `画面里应有足够的图形像素，实际 ${actual.ink}`);
  for (const k of ['bar_left_shift', 'bar_right_shift', 'stickers_shift', 'qr_shift'] as const) {
    assert(m[k].zeroRatio <= 1.05, `${k} 不平移时误差是最优平移的 ${m[k].zeroRatio} 倍（应 ≤ 1.05，说明两端对齐）`);
  }
  assert(actual.mean <= 1.5, `平均差异 ${actual.mean.toFixed(2)} 超过 1.5`);
  assert(actual.inkBadPct <= baseline.inkBadPct + 1, `大差异像素占比 ${actual.inkBadPct.toFixed(2)}% 明显高于纯压缩基准 ${baseline.inkBadPct.toFixed(2)}%`);
});

run('consistency').then((ok) => process.exit(ok ? 0 : 1));

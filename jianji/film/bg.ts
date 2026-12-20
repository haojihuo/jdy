/**
 * 《低代码》60 秒概念片 · 背景画面渲染器
 * 全部程序生成：逐帧用 Skia 绘制 → 管道送入 FFmpeg 编码；配乐由 audio.ts 生成后一起封装。
 * 文字不在这里画，由帧印模板在出片时叠加（见 make.ts）。
 *
 * 分镜（秒）
 *  0–7    创世：一点光 → 爆发成三维星空
 *  6–16   代码雨：字符瀑布加速，结尾故障闪烁
 *  15–16.6 冲击：画面坍缩成一道光，闪白
 *  16–27  构建：三维网格地平线，积木方块从天而降搭成结构
 *  26–37.5 拼装：应用界面组件飞入、图表生长、流程连线、发布涟漪
 *  37–46.5 连接：旋转的网络地球，弧线与脉冲
 *  46–55  加速：曲速光隧道
 *  55–60  定格：标志成形、扫光、淡出
 */
import { spawn } from 'node:child_process';
import path from 'node:path';
import { GlobalFonts, createCanvas } from '@napi-rs/canvas';

const W = 1920;
const H = 1080;
const FPS = 30;
const DUR = 60;
const N = FPS * DUR;
const LB = 138; // 2.39:1 宽银幕黑边高度
const OUT = process.argv[2] ?? '/repo/film/out/bg.mp4';
const AUDIO = process.argv[3] ?? '/repo/film/out/score.wav';
const ONLY = process.env.ONLY_FRAMES ? process.env.ONLY_FRAMES.split(',').map(Number) : null;

GlobalFonts.registerFromPath('/repo/fonts/NotoSansSC-Medium.otf', 'Noto Sans SC');
GlobalFonts.registerFromPath('/repo/fonts/NotoSansSC-Bold.otf', 'Noto Sans SC');

// ---------- 工具 ----------
function rng(seed: number) {
  return () => {
    seed |= 0;
    seed = (seed + 0x6d2b79f5) | 0;
    let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}
const R = rng(20261130);
const clamp = (v: number, a = 0, b = 1) => Math.max(a, Math.min(b, v));
const lerp = (a: number, b: number, t: number) => a + (b - a) * t;
const ss = (a: number, b: number, x: number) => {
  const t = clamp((x - a) / (b - a));
  return t * t * (3 - 2 * t);
};
const eo = (t: number) => 1 - Math.pow(1 - clamp(t), 3);
const ei = (t: number) => Math.pow(clamp(t), 3);
const win = (t: number, a: number, b: number, fi = 0.6, fo = 0.6) => ss(a, a + fi, t) * (1 - ss(b - fo, b, t));
const hash = (a: number, b: number, c = 0) => {
  let h = (a * 374761393 + b * 668265263 + c * 2147483647) | 0;
  h = Math.imul(h ^ (h >>> 13), 1274126177);
  return ((h ^ (h >>> 16)) >>> 0) / 4294967296;
};

const canvas = createCanvas(W, H);
const g = canvas.getContext('2d') as any;
const tmp = createCanvas(W, H);
const tg = tmp.getContext('2d') as any;

function glow(x: number, y: number, r: number, color: string, a: number) {
  if (a <= 0.001 || r <= 0) return;
  const gr = g.createRadialGradient(x, y, 0, x, y, r);
  gr.addColorStop(0, color);
  gr.addColorStop(1, 'rgba(0,0,0,0)');
  g.save();
  g.globalCompositeOperation = 'lighter';
  g.globalAlpha = clamp(a);
  g.fillStyle = gr;
  g.fillRect(x - r, y - r, r * 2, r * 2);
  g.restore();
}

/** 横向变形镜头光晕 */
function flare(x: number, y: number, a: number, color = 'rgba(80,200,255,1)') {
  if (a <= 0.001) return;
  g.save();
  g.globalCompositeOperation = 'lighter';
  g.globalAlpha = clamp(a);
  g.translate(x, y);
  g.scale(1, 0.018);
  const gr = g.createRadialGradient(0, 0, 0, 0, 0, W * 0.75);
  gr.addColorStop(0, 'rgba(255,255,255,1)');
  gr.addColorStop(0.08, color);
  gr.addColorStop(1, 'rgba(0,0,0,0)');
  g.fillStyle = gr;
  g.fillRect(-W, -W, W * 2, W * 2);
  g.restore();
  glow(x, y, 220, 'rgba(255,255,255,0.9)', a * 0.8);
}

// ---------- 1 创世：星空 ----------
const stars = Array.from({ length: 1500 }, () => ({
  x: (R() - 0.5) * 60,
  y: (R() - 0.5) * 34,
  z: R() * 40,
  hue: R() < 0.75 ? 195 + R() * 25 : 285 + R() * 30,
}));
function sceneGenesis(t: number, A: number) {
  if (A <= 0) return;
  const cx = W / 2;
  const cy = H / 2;
  // 中心光点：呼吸 → 2.0 秒爆发
  const pre = ss(0.2, 2.0, t);
  const pulse = 0.75 + 0.25 * Math.sin(t * 9);
  glow(cx, cy, 30 + 160 * pre * pulse, 'rgba(160,230,255,1)', A * (t < 2.4 ? pre : 1 - ss(2.0, 3.5, t) * 0.8));
  glow(cx, cy, 8 + 20 * pre, 'rgba(255,255,255,1)', A * (1 - ss(2.0, 2.6, t)));
  const burst = eo((t - 2.0) / 1.4);
  if (t < 2.0) return;
  const camZ = (t - 2) * 2.2;
  // 星云
  const neb = A * burst;
  glow(cx - 420 + Math.sin(t * 0.3) * 60, cy - 120, 700, 'rgba(90,40,200,0.55)', neb * 0.8);
  glow(cx + 460, cy + 140 + Math.cos(t * 0.25) * 50, 640, 'rgba(20,140,255,0.5)', neb * 0.7);
  glow(cx, cy, 520, 'rgba(120,210,255,0.35)', neb * 0.6);
  g.save();
  g.globalCompositeOperation = 'lighter';
  for (const s of stars) {
    const z = (((s.z - camZ) % 40) + 40) % 40 + 0.6;
    let sx = (900 * s.x) / z;
    let sy = (900 * s.y) / z;
    sx = cx + sx * burst;
    sy = cy + sy * burst;
    if (sx < -10 || sx > W + 10 || sy < -10 || sy > H + 10) continue;
    const b = clamp(1.5 - z / 40) * A;
    const r = clamp(6 / Math.sqrt(z), 1, 4.5);
    g.fillStyle = `hsla(${s.hue},90%,${70 + 25 * b}%,${b})`;
    g.fillRect(sx - r / 2, sy - r / 2, r, r);
  }
  g.restore();
  flare(cx, cy, A * (1 - ss(2.0, 3.2, t)) * ss(1.8, 2.0, t));
}

// ---------- 2 代码雨 ----------
const RAIN_CHARS = '01{}[]()<>/=;:+*#&$ABCDEFabcdef=>&&||?!'.split('');
const COLS = 96;
const cols = Array.from({ length: COLS }, (_, i) => ({ x: (i + 0.5) * (W / COLS) + (R() - 0.5) * 8, speed: 220 + R() * 380, off: R() * 2000, len: 10 + Math.floor(R() * 22), size: 20 + Math.floor(R() * 10) }));
function sceneRain(t: number, A: number) {
  if (A <= 0) return;
  const lt = t - 6;
  const accel = 1 + 2.5 * ei((t - 11) / 4.5);
  const travel = (s: number) => lt * s * (1 + 0.6 * ei((t - 11) / 4.5)) * (t > 11 ? accel * 0.6 : 1);
  g.save();
  g.translate(W / 2, H / 2);
  const z = 1 + 0.12 * ss(6, 15.5, t);
  g.scale(z, z);
  g.translate(-W / 2, -H / 2);
  for (let c = 0; c < COLS; c++) {
    const col = cols[c];
    const step = col.size * 1.15;
    const span = H + col.len * step;
    const head = ((travel(col.speed) + col.off) % span) - col.len * step * 0.2;
    g.font = `500 ${col.size}px "Noto Sans SC"`;
    for (let k = 0; k < col.len; k++) {
      const y = head - k * step;
      if (y < -step || y > H + step) continue;
      const ch = RAIN_CHARS[Math.floor(hash(c, k, Math.floor(t * 10 + c)) * RAIN_CHARS.length)];
      const f = 1 - k / col.len;
      if (k === 0) g.fillStyle = `rgba(230,250,255,${A})`;
      else g.fillStyle = `rgba(${lerp(60, 120, f)},${lerp(140, 235, f)},255,${A * Math.min(1, f * 1.25)})`;
      g.fillText(ch, col.x, y);
    }
  }
  g.restore();
  // 中央暗角突出文字
  const vg = g.createRadialGradient(W / 2, H / 2, 0, W / 2, H / 2, 620);
  vg.addColorStop(0, `rgba(0,0,0,${0.75 * A})`);
  vg.addColorStop(1, 'rgba(0,0,0,0)');
  g.fillStyle = vg;
  g.fillRect(0, 0, W, H);
}

/** 故障效果：水平切片错位 + 色块 */
function glitch(t: number, amt: number) {
  if (amt <= 0.01) return;
  tg.clearRect(0, 0, W, H);
  tg.drawImage(canvas, 0, 0);
  const n = Math.floor(6 + 14 * amt);
  const fr = Math.floor(t * FPS);
  for (let i = 0; i < n; i++) {
    const y = hash(fr, i, 1) * H;
    const h = 8 + hash(fr, i, 2) * 70 * amt;
    const dx = (hash(fr, i, 3) - 0.5) * 220 * amt;
    g.drawImage(tmp, 0, y, W, h, dx, y, W, h);
  }
  g.save();
  g.globalCompositeOperation = 'lighter';
  for (let i = 0; i < 4; i++) {
    if (hash(fr, i, 9) > amt) continue;
    g.fillStyle = i % 2 ? 'rgba(255,40,180,0.25)' : 'rgba(40,220,255,0.25)';
    g.fillRect(0, hash(fr, i, 7) * H, W, 4 + hash(fr, i, 8) * 30);
  }
  g.restore();
}

// ---------- 3 冲击 ----------
function sceneImpact(t: number) {
  const a = win(t, 15.3, 16.6, 0.5, 0.5);
  if (a <= 0) return;
  const pinch = ss(15.3, 15.95, t);
  const h = lerp(H * 0.6, 3, pinch) + (t > 16 ? (t - 16) * 1200 : 0);
  const gr = g.createLinearGradient(0, H / 2 - h / 2, 0, H / 2 + h / 2);
  gr.addColorStop(0, 'rgba(60,200,255,0)');
  gr.addColorStop(0.5, `rgba(220,250,255,${a})`);
  gr.addColorStop(1, 'rgba(60,200,255,0)');
  g.save();
  g.globalCompositeOperation = 'lighter';
  g.fillStyle = gr;
  g.fillRect(0, H / 2 - h / 2, W, h);
  g.restore();
  flare(W / 2, H / 2, ss(15.7, 16.0, t) * (1 - ss(16.0, 16.8, t)) * 1.2);
}

// ---------- 4 构建：三维网格 + 积木 ----------
const cubes: { x: number; z: number; y: number; s: number; t0: number; hue: number }[] = [];
{
  // 搭一个阶梯状结构，象征应用一层层搭起来
  const layout = [
    [-6, 40, 0], [-3, 40, 0], [0, 40, 0], [3, 40, 0], [6, 40, 0],
    [-4.5, 43, 0], [-1.5, 43, 0], [1.5, 43, 0], [4.5, 43, 0],
    [-3, 40, 3], [0, 40, 3], [3, 40, 3],
    [-1.5, 43, 3], [1.5, 43, 3],
    [0, 41.5, 6],
  ];
  layout.forEach(([x, z, y], i) => cubes.push({ x, z: z + 16, y, s: 2.7, t0: 18.2 + i * 0.42, hue: 190 + (i % 5) * 9 }));
}
function project(x: number, y: number, z: number, camZ: number, camY: number) {
  const dz = z - camZ;
  if (dz < 0.3) return null;
  const f = 1100;
  return { x: W / 2 + (f * x) / dz, y: H * 0.47 + (f * (camY - y)) / dz, dz };
}
function sceneGrid(t: number, A: number) {
  if (A <= 0) return;
  const lt = t - 16;
  const camZ = 26 * eo(lt / 5) + Math.max(0, lt - 5) * 0.6;
  const camY = 11 - 2.5 * eo(lt / 6);
  const hy = H * 0.47 + 0; // 地平线
  // 天空
  const sky = g.createLinearGradient(0, 0, 0, hy);
  sky.addColorStop(0, `rgba(4,2,16,${A})`);
  sky.addColorStop(1, `rgba(40,10,80,${A})`);
  g.fillStyle = sky;
  g.fillRect(0, 0, W, hy);
  const floor = g.createLinearGradient(0, hy, 0, H);
  floor.addColorStop(0, `rgba(30,6,60,${A})`);
  floor.addColorStop(1, `rgba(2,2,12,${A})`);
  g.fillStyle = floor;
  g.fillRect(0, hy, W, H - hy);
  glow(W / 2, hy, 900, 'rgba(255,60,200,0.55)', A * 0.7);
  glow(W / 2, hy, 420, 'rgba(120,220,255,0.6)', A * 0.6);
  // 网格
  g.save();
  g.globalCompositeOperation = 'lighter';
  g.lineWidth = 1.6;
  for (let x = -40; x <= 40; x += 3) {
    const p1 = project(x, 0, camZ + 0.6, camZ, camY);
    const p2 = project(x, 0, camZ + 90, camZ, camY);
    if (!p1 || !p2) continue;
    const gr = g.createLinearGradient(p1.x, p1.y, p2.x, p2.y);
    gr.addColorStop(0, `rgba(80,220,255,${0.75 * A})`);
    gr.addColorStop(1, 'rgba(80,220,255,0)');
    g.strokeStyle = gr;
    g.beginPath();
    g.moveTo(p1.x, p1.y);
    g.lineTo(p2.x, p2.y);
    g.stroke();
  }
  for (let z = Math.ceil(camZ / 3) * 3; z < camZ + 90; z += 3) {
    const p = project(0, 0, z, camZ, camY);
    if (!p) continue;
    const a = clamp(1 - (z - camZ) / 90) * 0.7 * A;
    g.strokeStyle = `rgba(80,220,255,${a})`;
    g.beginPath();
    g.moveTo(0, p.y);
    g.lineTo(W, p.y);
    g.stroke();
  }
  g.restore();
  // 方块：远的先画
  const list = cubes
    .map((c) => {
      const p = clamp((t - c.t0) / 0.7);
      if (p <= 0) return null;
      const bounce = p < 1 ? 1 - eo(p) : 0;
      const land = p >= 1 ? Math.exp(-(t - c.t0 - 0.7) * 9) * Math.sin((t - c.t0 - 0.7) * 30) * 0.25 : 0;
      return { ...c, yy: c.y + bounce * 16 + land, flash: Math.exp(-Math.max(0, t - c.t0 - 0.7) * 5) * (p >= 1 ? 1 : 0) };
    })
    .filter(Boolean)
    .sort((a, b) => b!.z - a!.z || a!.y - b!.y) as any[];
  for (const c of list) drawCube(c.x, c.yy, c.z, c.s, camZ, camY, c.hue, A, c.flash);
}
function drawCube(x: number, y: number, z: number, s: number, camZ: number, camY: number, hue: number, A: number, flash: number) {
  const h = s / 2;
  const v = [
    [x - h, y, z - h], [x + h, y, z - h], [x + h, y, z + h], [x - h, y, z + h],
    [x - h, y + s, z - h], [x + h, y + s, z - h], [x + h, y + s, z + h], [x - h, y + s, z + h],
  ].map(([a, b, c]) => project(a, b, c, camZ, camY));
  if (v.some((p) => !p)) return;
  const P = v as { x: number; y: number }[];
  const face = (idx: number[], fill: string) => {
    g.beginPath();
    g.moveTo(P[idx[0]].x, P[idx[0]].y);
    for (const i of idx.slice(1)) g.lineTo(P[i].x, P[i].y);
    g.closePath();
    g.fillStyle = fill;
    g.fill();
  };
  face([0, 1, 5, 4], `hsla(${hue},80%,${28 + 30 * flash}%,${0.85 * A})`); // 正面
  face(x > 0 ? [0, 3, 7, 4] : [1, 2, 6, 5], `hsla(${hue + 10},80%,${18 + 20 * flash}%,${0.85 * A})`); // 侧面
  face([4, 5, 6, 7], `hsla(${hue - 5},90%,${45 + 30 * flash}%,${0.9 * A})`); // 顶面
  g.save();
  g.globalCompositeOperation = 'lighter';
  g.strokeStyle = `hsla(${hue},100%,75%,${(0.65 + 0.35 * flash) * A})`;
  g.lineWidth = 2;
  for (const [a, b] of [[0, 1], [1, 5], [5, 4], [4, 0], [4, 7], [7, 6], [6, 5], [x > 0 ? 0 : 1, x > 0 ? 3 : 2], [x > 0 ? 3 : 2, x > 0 ? 7 : 6]]) {
    g.beginPath();
    g.moveTo(P[a].x, P[a].y);
    g.lineTo(P[b].x, P[b].y);
    g.stroke();
  }
  g.restore();
  if (flash > 0.05) glow((P[0].x + P[6].x) / 2, P[0].y, 180, 'rgba(120,230,255,1)', flash * 0.5 * A);
}

// ---------- 5 拼装：应用界面 ----------
const UX = W / 2 - 560;
const UY = 175;
function rr(x: number, y: number, w: number, h: number, r: number) {
  g.beginPath();
  g.moveTo(x + r, y);
  g.arcTo(x + w, y, x + w, y + h, r);
  g.arcTo(x + w, y + h, x, y + h, r);
  g.arcTo(x, y + h, x, y, r);
  g.arcTo(x, y, x + w, y, r);
  g.closePath();
}
function card(x: number, y: number, w: number, h: number, a: number, title?: string) {
  if (a <= 0) return;
  g.save();
  g.globalAlpha = a;
  rr(x, y, w, h, 14);
  const gr = g.createLinearGradient(x, y, x, y + h);
  gr.addColorStop(0, 'rgba(40,60,120,0.75)');
  gr.addColorStop(1, 'rgba(14,20,48,0.85)');
  g.fillStyle = gr;
  g.fill();
  g.strokeStyle = 'rgba(110,200,255,0.55)';
  g.lineWidth = 1.5;
  g.stroke();
  if (title) {
    g.fillStyle = 'rgba(200,230,255,0.9)';
    g.font = '500 18px "Noto Sans SC"';
    g.fillText(title, x + 18, y + 32);
  }
  g.restore();
}
function flyIn(t: number, t0: number, i: number) {
  const p = eo((t - t0) / 0.8);
  const ang = hash(i, 7) * Math.PI * 2;
  return { a: p, dx: Math.cos(ang) * 260 * (1 - p), dy: Math.sin(ang) * 200 * (1 - p) };
}
function sceneUI(t: number, A: number) {
  if (A <= 0) return;
  // 背景
  const bg = g.createRadialGradient(W / 2, H * 0.45, 50, W / 2, H * 0.45, 1100);
  bg.addColorStop(0, `rgba(18,30,70,${A})`);
  bg.addColorStop(1, `rgba(3,5,14,${A})`);
  g.fillStyle = bg;
  g.fillRect(0, 0, W, H);
  g.fillStyle = `rgba(110,170,255,${0.12 * A})`;
  for (let x = 0; x < W; x += 40) for (let y = 0; y < H; y += 40) g.fillRect(x, y, 2, 2);
  // 收尾：整体缩小成一点
  const out = ss(36.6, 37.6, t);
  g.save();
  g.translate(W / 2, H * 0.45);
  const sc = lerp(1, 0.05, ei(out)) * (1 + 0.03 * Math.sin((t - 26) * 0.5));
  g.scale(sc, sc);
  g.translate(-W / 2, -H * 0.45);
  g.globalAlpha = A;
  const frame = flyIn(t, 26.3, 0);
  card(UX + frame.dx, UY + frame.dy, 1120, 600, frame.a * A);
  // 顶栏
  if (frame.a > 0) {
    g.save();
    g.globalAlpha = frame.a * A;
    g.fillStyle = 'rgba(255,255,255,0.08)';
    g.fillRect(UX + frame.dx, UY + frame.dy, 1120, 52);
    ['#ff5f56', '#ffbd2e', '#27c93f'].forEach((c, i) => {
      g.fillStyle = c;
      g.beginPath();
      g.arc(UX + frame.dx + 24 + i * 22, UY + frame.dy + 26, 6, 0, 7);
      g.fill();
    });
    g.fillStyle = 'rgba(210,235,255,0.85)';
    g.font = '500 18px "Noto Sans SC"';
    g.fillText('新建应用 · 销售管理', UX + frame.dx + 110, UY + frame.dy + 33);
    // 侧栏组件库
    for (let i = 0; i < 7; i++) {
      const a = eo((t - 26.8 - i * 0.12) / 0.5);
      g.globalAlpha = a * frame.a * A;
      rr(UX + frame.dx + 18, UY + frame.dy + 74 + i * 66, 176, 50, 10);
      g.fillStyle = 'rgba(80,140,255,0.16)';
      g.fill();
      g.fillStyle = 'rgba(190,220,255,0.8)';
      g.fillText(['表单', '表格', '图表', '流程', '按钮', '数据源', '权限'][i], UX + frame.dx + 62, UY + frame.dy + 106 + i * 66);
      g.fillStyle = 'rgba(120,200,255,0.9)';
      g.fillRect(UX + frame.dx + 34, UY + frame.dy + 90 + i * 66, 16, 16);
    }
    g.restore();
  }
  const ox = UX + 220;
  const oy = UY + 72;
  // 图表卡片
  const c1 = flyIn(t, 27.0, 1);
  card(ox + c1.dx, oy + c1.dy, 430, 240, c1.a * A, '月度销售额');
  for (let i = 0; i < 8; i++) {
    const hgt = (0.3 + 0.7 * hash(i, 3)) * 150 * eo((t - 28.2 - i * 0.08) / 0.7);
    const gx = ox + c1.dx + 28 + i * 48;
    const gy = oy + c1.dy + 215;
    const gr = g.createLinearGradient(0, gy - hgt, 0, gy);
    gr.addColorStop(0, 'rgba(110,230,255,0.95)');
    gr.addColorStop(1, 'rgba(60,90,255,0.6)');
    g.globalAlpha = c1.a * A;
    g.fillStyle = gr;
    g.fillRect(gx, gy - hgt, 30, hgt);
  }
  // 表单卡片
  const c2 = flyIn(t, 27.5, 2);
  card(ox + 460 + c2.dx, oy + c2.dy, 420, 240, c2.a * A, '客户信息');
  for (let i = 0; i < 3; i++) {
    const fx = ox + 460 + c2.dx + 20;
    const fy = oy + c2.dy + 56 + i * 58;
    g.globalAlpha = c2.a * A;
    rr(fx, fy, 380, 40, 8);
    g.strokeStyle = 'rgba(140,200,255,0.5)';
    g.stroke();
    const typed = clamp((t - 28.6 - i * 0.7) / 0.6);
    const txt = ['张三 · 华东区', '138 **** 8888', '意向：企业版'][i];
    g.fillStyle = 'rgba(220,240,255,0.9)';
    g.font = '400 17px "Noto Sans SC"';
    g.fillText(txt.slice(0, Math.floor(txt.length * typed)), fx + 14, fy + 26);
  }
  // 表格卡片
  const c3 = flyIn(t, 28.0, 3);
  card(ox + c3.dx, oy + 262 + c3.dy, 430, 248, c3.a * A, '订单列表');
  for (let i = 0; i < 5; i++) {
    const a = eo((t - 29.2 - i * 0.15) / 0.4);
    g.globalAlpha = a * c3.a * A;
    g.fillStyle = i % 2 ? 'rgba(255,255,255,0.05)' : 'rgba(255,255,255,0.1)';
    g.fillRect(ox + c3.dx + 16, oy + 262 + c3.dy + 50 + i * 38, 398, 32);
    g.fillStyle = 'rgba(120,220,255,0.8)';
    g.fillRect(ox + c3.dx + 28, oy + 262 + c3.dy + 62 + i * 38, 90 + hash(i, 5) * 60, 8);
    g.fillStyle = 'rgba(255,200,90,0.8)';
    g.fillRect(ox + c3.dx + 320, oy + 262 + c3.dy + 62 + i * 38, 60, 8);
  }
  // 流程卡片：由光标拖入
  const drag = eo((t - 30.4) / 1.3);
  const fx0 = UX + 30;
  const fy0 = UY + 380;
  const fx1 = ox + 460;
  const fy1 = oy + 262;
  const fx = lerp(fx0, fx1, drag);
  const fy = lerp(fy0, fy1, drag) - Math.sin(drag * Math.PI) * 60;
  const c4a = ss(30.1, 30.4, t);
  card(fx, fy, 420, 248, c4a * A, '审批流程');
  const nodes = [[60, 140], [170, 90], [170, 190], [290, 140], [370, 140]];
  const flowP = clamp((t - 32.0) / 1.8);
  g.save();
  g.globalAlpha = c4a * A;
  const edges = [[0, 1], [0, 2], [1, 3], [2, 3], [3, 4]];
  edges.forEach(([a, b], i) => {
    const p = clamp(flowP * 5 - i);
    if (p <= 0) return;
    const [x1, y1] = nodes[a];
    const [x2, y2] = nodes[b];
    g.strokeStyle = 'rgba(120,230,255,0.85)';
    g.lineWidth = 2.5;
    g.beginPath();
    g.moveTo(fx + x1, fy + y1);
    g.lineTo(fx + lerp(x1, x2, p), fy + lerp(y1, y2, p));
    g.stroke();
    if (t > 34) {
      const q = ((t * 0.9 + i * 0.2) % 1);
      glow(fx + lerp(x1, x2, q), fy + lerp(y1, y2, q), 18, 'rgba(160,240,255,1)', 0.9 * A);
    }
  });
  nodes.forEach(([x, y], i) => {
    const p = eo(flowP * 5 - i + 0.5);
    if (p <= 0) return;
    g.fillStyle = i === 4 ? 'rgba(80,230,140,0.95)' : 'rgba(90,150,255,0.95)';
    g.beginPath();
    g.arc(fx + x, fy + y, 16 * p, 0, 7);
    g.fill();
  });
  g.restore();
  // 光标
  if (t > 29.8 && t < 32.2) {
    const cx = fx + 200;
    const cy = fy + 30;
    g.save();
    g.globalAlpha = A * win(t, 29.8, 32.2, 0.3, 0.3);
    g.translate(cx, cy);
    g.fillStyle = '#fff';
    g.strokeStyle = '#000';
    g.lineWidth = 2;
    g.beginPath();
    g.moveTo(0, 0);
    g.lineTo(0, 30);
    g.lineTo(8, 22);
    g.lineTo(14, 36);
    g.lineTo(19, 34);
    g.lineTo(13, 20);
    g.lineTo(24, 20);
    g.closePath();
    g.fill();
    g.stroke();
    g.restore();
  }
  // 发布：按钮 + 涟漪
  const pub = ss(34.3, 34.7, t);
  if (pub > 0) {
    const bx = UX + 1120 - 150;
    const by = UY + 10;
    g.save();
    g.globalAlpha = pub * A;
    rr(bx, by, 120, 34, 17);
    g.fillStyle = t > 35 ? 'rgba(60,220,130,0.95)' : 'rgba(70,130,255,0.95)';
    g.fill();
    g.fillStyle = '#fff';
    g.font = '700 17px "Noto Sans SC"';
    g.fillText(t > 35 ? '已发布 ✓' : '一键发布', bx + 22, by + 23);
    g.restore();
    for (let k = 0; k < 3; k++) {
      const rp = clamp((t - 35.0 - k * 0.25) / 1.4);
      if (rp <= 0 || rp >= 1) continue;
      g.save();
      g.globalCompositeOperation = 'lighter';
      g.strokeStyle = `rgba(120,240,200,${(1 - rp) * 0.8 * A})`;
      g.lineWidth = 3;
      g.beginPath();
      g.ellipse(W / 2, H * 0.45, 200 + rp * 900, 120 + rp * 520, 0, 0, 7);
      g.stroke();
      g.restore();
    }
  }
  g.restore();
  glow(W / 2, H * 0.45, 600, 'rgba(255,255,255,1)', ss(37.0, 37.5, t) * (1 - ss(37.5, 38.0, t)) * A);
}

// ---------- 6 连接：网络地球 ----------
const SPH = 760;
const sph = Array.from({ length: SPH }, (_, i) => {
  const y = 1 - (i / (SPH - 1)) * 2;
  const r = Math.sqrt(1 - y * y);
  const th = Math.PI * (3 - Math.sqrt(5)) * i;
  return [Math.cos(th) * r, y, Math.sin(th) * r];
});
const arcs = Array.from({ length: 46 }, () => [Math.floor(R() * SPH), Math.floor(R() * SPH), R()]);
function sceneGlobe(t: number, A: number) {
  if (A <= 0) return;
  const bg = g.createRadialGradient(W / 2, H / 2, 100, W / 2, H / 2, 1200);
  bg.addColorStop(0, `rgba(10,20,50,${A})`);
  bg.addColorStop(1, `rgba(2,3,10,${A})`);
  g.fillStyle = bg;
  g.fillRect(0, 0, W, H);
  const lt = t - 37;
  const rot = lt * 0.32;
  const rad = 330 * lerp(0.4, 1, eo(lt / 1.6)) * (1 + 0.04 * lt / 9);
  const cx = W / 2;
  const cy = H * 0.45;
  const tilt = 0.35;
  const P = (v: number[]) => {
    const x = v[0] * Math.cos(rot) - v[2] * Math.sin(rot);
    const z0 = v[0] * Math.sin(rot) + v[2] * Math.cos(rot);
    const y = v[1] * Math.cos(tilt) - z0 * Math.sin(tilt);
    const z = v[1] * Math.sin(tilt) + z0 * Math.cos(tilt);
    return { x: cx + x * rad, y: cy + y * rad, z };
  };
  glow(cx, cy, rad * 1.6, 'rgba(60,140,255,0.35)', A);
  g.save();
  g.globalCompositeOperation = 'lighter';
  for (let i = 0; i < SPH; i++) {
    const p = P(sph[i]);
    const front = (p.z + 1) / 2;
    const s = 1.2 + 2 * front;
    g.fillStyle = `rgba(${lerp(60, 150, front)},${lerp(120, 230, front)},255,${(0.15 + 0.8 * front) * A})`;
    g.fillRect(p.x - s / 2, p.y - s / 2, s, s);
  }
  // 弧线与脉冲
  arcs.forEach(([a, b, ph], i) => {
    const appear = clamp((lt - 1 - i * 0.12) / 0.8);
    if (appear <= 0) return;
    const va = sph[a];
    const vb = sph[b];
    const pts: { x: number; y: number; z: number }[] = [];
    for (let k = 0; k <= 24; k++) {
      const u = k / 24;
      let v = [lerp(va[0], vb[0], u), lerp(va[1], vb[1], u), lerp(va[2], vb[2], u)];
      const len = Math.hypot(v[0], v[1], v[2]) || 1;
      const lift = 1 + 0.25 * Math.sin(Math.PI * u);
      v = v.map((c) => (c / len) * lift);
      pts.push(P(v));
    }
    const vis = pts.filter((p) => p.z > -0.2).length / pts.length;
    if (vis < 0.6) return;
    g.strokeStyle = `rgba(255,${120 + 100 * (i % 2)},220,${0.45 * appear * A})`;
    g.lineWidth = 1.5;
    g.beginPath();
    const upto = Math.floor(appear * 24);
    pts.slice(0, upto + 1).forEach((p, k) => (k ? g.lineTo(p.x, p.y) : g.moveTo(p.x, p.y)));
    g.stroke();
    const q = (lt * 0.5 + (ph as number)) % 1;
    const pp = pts[Math.floor(q * 24)];
    if (appear >= 1) glow(pp.x, pp.y, 16, 'rgba(255,220,255,1)', A);
  });
  g.restore();
  // 轨道环
  for (let k = 0; k < 2; k++) {
    g.save();
    g.translate(cx, cy);
    g.rotate(0.3 + k * 0.9 + lt * 0.05);
    g.strokeStyle = `rgba(120,200,255,${0.25 * A})`;
    g.lineWidth = 1.2;
    g.beginPath();
    g.ellipse(0, 0, rad * (1.35 + k * 0.2), rad * 0.32, 0, 0, 7);
    g.stroke();
    const ang = lt * (0.8 - k * 0.3);
    glow(Math.cos(ang) * rad * (1.35 + k * 0.2), Math.sin(ang) * rad * 0.32, 22, 'rgba(180,240,255,1)', A);
    g.restore();
  }
}

// ---------- 7 加速：曲速隧道 ----------
const streaks = Array.from({ length: 1100 }, () => ({ a: R() * Math.PI * 2, r: 0.4 + R() * 6, z: R() * 60, c: R() }));
function sceneWarp(t: number, A: number) {
  if (A <= 0) return;
  g.fillStyle = `rgba(2,2,10,${A})`;
  g.fillRect(0, 0, W, H);
  const lt = t - 46;
  const speed = lerp(8, 140, ei(lt / 8.2));
  const dist = 8 * lt + (140 - 8) * Math.pow(clamp(lt / 8.2), 4) * 8.2 / 4;
  const collapse = ss(54.0, 55.0, t);
  const cx = W / 2;
  const cy = H / 2;
  g.save();
  g.globalCompositeOperation = 'lighter';
  g.lineCap = 'round';
  for (const s of streaks) {
    const z = (((s.z - dist) % 60) + 60) % 60 + 0.5;
    const z2 = z + Math.min(18, speed * 0.05);
    const k = 700 * (1 - collapse * 0.9);
    const x1 = cx + (Math.cos(s.a) * s.r * k) / z;
    const y1 = cy + (Math.sin(s.a) * s.r * k) / z;
    const x2 = cx + (Math.cos(s.a) * s.r * k) / z2;
    const y2 = cy + (Math.sin(s.a) * s.r * k) / z2;
    const b = clamp(1.3 - z / 60) * A;
    g.strokeStyle = s.c < 0.6 ? `rgba(120,220,255,${b})` : s.c < 0.85 ? `rgba(255,255,255,${b})` : `rgba(255,90,210,${b})`;
    g.lineWidth = clamp(3 / Math.sqrt(z), 0.6, 3);
    g.beginPath();
    g.moveTo(x1, y1);
    g.lineTo(x2, y2);
    g.stroke();
  }
  g.restore();
  glow(cx, cy, 260 + 400 * ei(lt / 8.5), 'rgba(140,200,255,0.9)', A * (0.4 + 0.6 * ei(lt / 8.5)));
}

// ---------- 8 定格：标志 ----------
const motes = Array.from({ length: 220 }, () => ({ x: R() * W, y: R() * H, s: 0.5 + R() * 2, v: 8 + R() * 30 }));
function sceneEnd(t: number, A: number) {
  if (A <= 0) return;
  const lt = t - 55;
  const bg = g.createRadialGradient(W / 2, H * 0.45, 50, W / 2, H * 0.45, 1300);
  bg.addColorStop(0, `rgba(16,28,70,${A})`);
  bg.addColorStop(1, `rgba(2,3,10,${A})`);
  g.fillStyle = bg;
  g.fillRect(0, 0, W, H);
  g.save();
  g.globalCompositeOperation = 'lighter';
  for (const m of motes) {
    const y = (((m.y - lt * m.v) % H) + H) % H;
    g.fillStyle = `rgba(150,210,255,${0.35 * A})`;
    g.fillRect(m.x, y, m.s, m.s);
  }
  g.restore();
  // 标志：六边形外框 + 三块积木
  const cx = W / 2;
  const cy = 300;
  const p = eo((lt - 0.3) / 1.2);
  g.save();
  g.globalAlpha = A;
  g.translate(cx, cy);
  g.rotate((1 - p) * -0.6);
  g.scale(0.6 + 0.4 * p, 0.6 + 0.4 * p);
  g.strokeStyle = `rgba(120,220,255,${p})`;
  g.lineWidth = 5;
  g.beginPath();
  for (let i = 0; i < 6; i++) {
    const a = Math.PI / 6 + (i * Math.PI) / 3;
    const ex = Math.cos(a) * 92;
    const ey = Math.sin(a) * 92;
    i ? g.lineTo(ex, ey) : g.moveTo(ex, ey);
  }
  g.closePath();
  g.stroke();
  const blocks = [[-38, 6, 34, 34], [-38, -32, 34, 34], [4, 6, 34, 34]];
  blocks.forEach(([x, y, w, h], i) => {
    const q = eo((lt - 0.8 - i * 0.25) / 0.5);
    if (q <= 0) return;
    g.fillStyle = i === 2 ? `rgba(255,90,210,${q})` : `rgba(110,210,255,${q})`;
    g.fillRect(x, y - (1 - q) * 60, w, h);
  });
  g.restore();
  glow(cx, cy, 260, 'rgba(90,180,255,0.6)', A * p);
  // 扫光
  // 扫光：只在标志的六边形范围内
  const sw = clamp((lt - 1.8) / 0.9);
  if (sw > 0 && sw < 1) {
    g.save();
    g.beginPath();
    for (let i = 0; i < 6; i++) {
      const a = Math.PI / 6 + (i * Math.PI) / 3;
      const ex = cx + Math.cos(a) * 95;
      const ey = cy + Math.sin(a) * 95;
      i ? g.lineTo(ex, ey) : g.moveTo(ex, ey);
    }
    g.closePath();
    g.clip();
    g.globalCompositeOperation = 'lighter';
    g.translate(lerp(cx - 150, cx + 150, eo(sw)), cy);
    g.rotate(0.35);
    const gr = g.createLinearGradient(-36, 0, 36, 0);
    gr.addColorStop(0, 'rgba(255,255,255,0)');
    gr.addColorStop(0.5, `rgba(220,245,255,${0.6 * A})`);
    gr.addColorStop(1, 'rgba(255,255,255,0)');
    g.fillStyle = gr;
    g.fillRect(-36, -160, 72, 320);
    g.restore();
  }
  flare(cx, cy, A * (1 - ss(55.0, 56.2, t)) * 1.1, 'rgba(255,120,220,1)');
}

// ---------- 后期 ----------
const grains = Array.from({ length: 6 }, (_, k) => {
  const c = createCanvas(256, 256);
  const x = c.getContext('2d');
  const img = x.createImageData(256, 256);
  const r = rng(k + 1);
  for (let i = 0; i < 256 * 256; i++) {
    const v = Math.floor(r() * 255);
    img.data[i * 4] = v;
    img.data[i * 4 + 1] = v;
    img.data[i * 4 + 2] = v;
    img.data[i * 4 + 3] = 255;
  }
  x.putImageData(img, 0, 0);
  return c;
});
function post(t: number, frame: number) {
  // 暗角
  const vg = g.createRadialGradient(W / 2, H / 2, H * 0.35, W / 2, H / 2, H * 1.05);
  vg.addColorStop(0, 'rgba(0,0,0,0)');
  vg.addColorStop(1, 'rgba(0,0,0,0.6)');
  g.fillStyle = vg;
  g.fillRect(0, 0, W, H);
  // 胶片颗粒
  g.save();
  g.globalCompositeOperation = 'overlay';
  g.globalAlpha = 0.07;
  const gc = grains[frame % grains.length];
  for (let x = 0; x < W; x += 256) for (let y = 0; y < H; y += 256) g.drawImage(gc, x, y);
  g.restore();
  // 闪白
  const flash = Math.max(1 - ss(16.0, 16.7, t), 0) * ss(15.92, 16.0, t) + Math.max(1 - ss(55.0, 55.8, t), 0) * ss(54.92, 55.0, t) * 0.9 + (1 - ss(37.4, 38.0, t)) * ss(37.25, 37.4, t) * 0.6;
  if (flash > 0) {
    g.fillStyle = `rgba(235,248,255,${clamp(flash)})`;
    g.fillRect(0, 0, W, H);
  }
  // 结尾黑场
  const fade = ss(59.0, 60.0, t);
  if (fade > 0) {
    g.fillStyle = `rgba(0,0,0,${fade})`;
    g.fillRect(0, 0, W, H);
  }
  // 宽银幕黑边：开头从全画幅收进来
  const lb = LB * eo(t / 1.5);
  g.fillStyle = '#000';
  g.fillRect(0, 0, W, lb);
  g.fillRect(0, H - lb, W, lb);
}

function shake(t: number) {
  const hits = [16.0, 26.0, 37.4, 46.0, 55.0];
  let amp = 0;
  for (const h of hits) if (t >= h) amp += 14 * Math.exp(-(t - h) * 6);
  return { x: (hash(Math.floor(t * 60), 1) - 0.5) * amp, y: (hash(Math.floor(t * 60), 2) - 0.5) * amp };
}

function renderFrame(i: number) {
  const t = i / FPS;
  g.setTransform(1, 0, 0, 1, 0, 0);
  g.globalAlpha = 1;
  g.globalCompositeOperation = 'source-over';
  g.fillStyle = '#02030a';
  g.fillRect(0, 0, W, H);
  const sh = shake(t);
  g.save();
  g.translate(sh.x, sh.y);
  sceneGenesis(t, win(t, -1, 7.2, 0.5, 1.2));
  sceneRain(t, win(t, 6.0, 15.9, 1.4, 0.6));
  sceneGrid(t, win(t, 16.0, 27.0, 0.15, 1.0));
  sceneUI(t, win(t, 26.2, 38.0, 0.8, 0.6));
  sceneGlobe(t, win(t, 37.5, 46.6, 0.4, 0.6));
  sceneWarp(t, win(t, 46.0, 55.1, 0.3, 0.2));
  sceneEnd(t, win(t, 55.0, 61, 0.1, 0.1));
  sceneImpact(t);
  g.restore();
  glitch(t, ss(13.6, 15.2, t) * (1 - ss(15.6, 15.9, t)) + (t > 45.6 && t < 46.1 ? 0.6 : 0));
  post(t, i);
}

async function main() {
  if (ONLY) {
    for (const f of ONLY) {
      renderFrame(f);
      const p = path.join(path.dirname(OUT), `frame_${String(f).padStart(4, '0')}.png`);
      (await import('node:fs')).writeFileSync(p, canvas.toBuffer('image/png'));
      console.log('wrote', p);
    }
    return;
  }
  const ff = spawn(
    'ffmpeg',
    ['-v', 'error', '-y', '-f', 'rawvideo', '-pix_fmt', 'rgba', '-s', `${W}x${H}`, '-r', String(FPS), '-i', 'pipe:0', '-i', AUDIO,
     '-c:v', 'libx264', '-preset', 'medium', '-crf', '15', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '256k', '-shortest', '-movflags', '+faststart', OUT],
    { stdio: ['pipe', 'inherit', 'inherit'] },
  );
  const t0 = Date.now();
  for (let i = 0; i < N; i++) {
    renderFrame(i);
    const d = g.getImageData(0, 0, W, H).data as Uint8ClampedArray;
    if (!ff.stdin.write(Buffer.from(d.buffer, d.byteOffset, d.byteLength))) await new Promise((r) => ff.stdin.once('drain', r));
    if (i % 150 === 0) console.log(`frame ${i}/${N} · ${((Date.now() - t0) / 1000).toFixed(1)}s`);
  }
  ff.stdin.end();
  await new Promise((r) => ff.on('close', r));
  console.log(`done in ${((Date.now() - t0) / 1000).toFixed(1)}s → ${OUT}`);
}
main();

// 宣传片动画引擎：工具函数、背景、v2 各场景。index.html（v2 主片）与 series.html（系列短片）共用。
// 加载前可用 window.VIEW / SHOT_DIR / EXTRA_SHOTS / TITLE_PREFIX / TITLE_DEFAULT / BADGE_DY / CAPS 定制。
'use strict';
const TITLE_PREFIX = window.TITLE_PREFIX ?? '津点云平台 · ';
const TITLE_DEFAULT = window.TITLE_DEFAULT ?? '津点云平台';
const BADGE_DY = window.BADGE_DY || 0;
// 场景字幕按片覆盖：CAPS[key] = null（不显示）或 [[t0,t1], ...其余参数]（替换时间与文案）
function capt(key, args, fn) {
  const c = (window.CAPS || {})[key];
  if (c === null) return;
  if (c === undefined) return fn(...args);
  return fn(args[0], c[0][0], c[0][1], ...c.slice(1));
}
const W = (window.VIEW || {}).w || 1920, H = (window.VIEW || {}).h || 1080, CX = W / 2, CY = H / 2;
const cv = document.getElementById('c');
const ctx = cv.getContext('2d');
const FONT = '"PingFang SC","Hiragino Sans GB","Heiti SC","Microsoft YaHei",sans-serif';

// ---------- 色板 ----------
const C = {
  bg: '#03050b', cyan: '#3df2ff', blue: '#2d6bff', violet: '#8a5cff',
  pink: '#ff4fa3', gold: '#ffc85a', red: '#ff3b4f', green: '#38f5a0', white: '#ffffff',
};

// ---------- 工具 ----------
const clamp = (x, a = 0, b = 1) => Math.min(b, Math.max(a, x));
const lerp = (a, b, t) => a + (b - a) * t;
const prog = (t, a, b) => clamp((t - a) / (b - a));
const E = {
  outCubic: t => 1 - Math.pow(1 - t, 3),
  inCubic: t => t * t * t,
  inOutCubic: t => t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2,
  outExpo: t => t >= 1 ? 1 : 1 - Math.pow(2, -10 * t),
  inExpo: t => t <= 0 ? 0 : Math.pow(2, 10 * t - 10),
  outBack: t => { const c1 = 1.70158, c3 = c1 + 1; return 1 + c3 * Math.pow(t - 1, 3) + c1 * Math.pow(t - 1, 2); },
  inOutSine: t => -(Math.cos(Math.PI * t) - 1) / 2,
};
function rnd(i) { const x = Math.sin(i * 127.1 + 311.7) * 43758.5453; return x - Math.floor(x); }
function hexA(hex, a) {
  const n = parseInt(hex.slice(1), 16);
  return `rgba(${n >> 16},${(n >> 8) & 255},${n & 255},${a})`;
}
function font(size, weight = 600) { return `${weight} ${size}px ${FONT}`; }
// 进出场包络：[a,b] 内淡入 fin 秒、淡出 fout 秒
function env(u, a, b, fin = .4, fout = .4) {
  return Math.min(E.outCubic(prog(u, a, a + fin)), 1 - E.inCubic(prog(u, b - fout, b)));
}

function rr(x, y, w, h, r) {
  ctx.beginPath();
  ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
}
function glass(x, y, w, h, r = 18, a = 1, edge = C.cyan) {
  ctx.save();
  ctx.globalAlpha *= a;
  rr(x, y, w, h, r);
  const g = ctx.createLinearGradient(x, y, x, y + h);
  g.addColorStop(0, 'rgba(30,48,92,0.72)'); g.addColorStop(1, 'rgba(10,16,36,0.82)');
  ctx.fillStyle = g; ctx.fill();
  ctx.lineWidth = 1.5; ctx.strokeStyle = hexA(edge, .38); ctx.stroke();
  // 顶部高光
  ctx.beginPath(); ctx.moveTo(x + r, y + 1); ctx.lineTo(x + w - r, y + 1);
  ctx.strokeStyle = 'rgba(255,255,255,0.18)'; ctx.stroke();
  ctx.restore();
}
function glowDot(x, y, r, color, a = 1) {
  ctx.save();
  ctx.globalCompositeOperation = 'lighter';
  const g = ctx.createRadialGradient(x, y, 0, x, y, r);
  g.addColorStop(0, hexA(color, a)); g.addColorStop(.25, hexA(color, a * .35)); g.addColorStop(1, hexA(color, 0));
  ctx.fillStyle = g; ctx.fillRect(x - r, y - r, r * 2, r * 2);
  ctx.restore();
}

// 文字：逐字入场（模糊、上浮）、可选出场
function txt(str, x, y, o) {
  o = Object.assign({ size: 48, weight: 600, color: '#fff', u: 99, stagger: .035, dur: .6, align: 'center',
    spacing: 0, blur: 14, glow: 0, glowColor: C.cyan, outAt: null, outDur: .4, alpha: 1, grad: null, rise: .45 }, o);
  ctx.save();
  ctx.font = font(o.size, o.weight);
  ctx.textBaseline = 'middle';
  const chars = [...str];
  const ws = chars.map(c => ctx.measureText(c).width);
  const total = ws.reduce((a, b) => a + b, 0) + o.spacing * (chars.length - 1);
  let cx = o.align === 'center' ? x - total / 2 : o.align === 'right' ? x - total : x;
  let fill = o.color;
  if (o.grad) {
    const g = ctx.createLinearGradient(cx, y - o.size / 2, cx + total, y + o.size / 2);
    o.grad.forEach((c, i) => g.addColorStop(i / (o.grad.length - 1), c));
    fill = g;
  }
  for (let i = 0; i < chars.length; i++) {
    let p = E.outCubic(prog(o.u, i * o.stagger, i * o.stagger + o.dur));
    if (o.outAt !== null) {
      const q = prog(o.u, o.outAt + i * o.stagger * .5, o.outAt + i * o.stagger * .5 + o.outDur);
      p = Math.min(p, 1 - E.inCubic(q));
    }
    if (p > 0.001) {
      ctx.globalAlpha = p * o.alpha;
      const b = (1 - p) * o.blur;
      ctx.filter = b > .3 ? `blur(${b.toFixed(1)}px)` : 'none';
      if (o.glow) { ctx.shadowColor = o.glowColor; ctx.shadowBlur = o.glow * p; }
      ctx.fillStyle = fill;
      ctx.fillText(chars[i], cx, y + (1 - p) * o.size * o.rise);
    }
    cx += ws[i] + o.spacing;
  }
  ctx.restore();
  return total;
}
function label(str, x, y, size, color, align = 'left', weight = 500, a = 1) {
  ctx.save(); ctx.globalAlpha *= a; ctx.font = font(size, weight); ctx.fillStyle = color;
  ctx.textAlign = align; ctx.textBaseline = 'middle'; ctx.fillText(str, x, y); ctx.restore();
}
// 色差文字（冲击用）
function rgbSplit(str, x, y, size, weight, amt, a = 1) {
  ctx.save();
  ctx.font = font(size, weight); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
  ctx.globalCompositeOperation = 'lighter'; ctx.globalAlpha = a;
  ctx.fillStyle = '#ff2050'; ctx.fillText(str, x - amt, y);
  ctx.fillStyle = '#20ff90'; ctx.fillText(str, x, y + amt * .3);
  ctx.fillStyle = '#3060ff'; ctx.fillText(str, x + amt, y);
  ctx.restore();
}

// ---------- 背景 ----------
function background(u, tint = C.blue, tint2 = C.violet, k = 1) {
  ctx.fillStyle = C.bg; ctx.fillRect(0, 0, W, H);
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  const a = .22 * k;
  let g = ctx.createRadialGradient(CX + Math.sin(u * .3) * 300, CY - 120, 0, CX, CY, 900);
  g.addColorStop(0, hexA(tint, a)); g.addColorStop(1, hexA(tint, 0));
  ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
  g = ctx.createRadialGradient(CX + 500 + Math.cos(u * .25) * 200, CY + 260, 0, CX + 500, CY + 260, 700);
  g.addColorStop(0, hexA(tint2, a * .8)); g.addColorStop(1, hexA(tint2, 0));
  ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
  ctx.restore();
}
// 透视网格地面
function gridFloor(u, a = .35, color = C.cyan, speed = 60, horizon = 640) {
  ctx.save(); ctx.globalAlpha = a; ctx.strokeStyle = hexA(color, .5); ctx.lineWidth = 1;
  const f = 500;
  for (let i = -30; i <= 30; i++) {
    const X = i * 160;
    ctx.beginPath();
    ctx.moveTo(CX + X * f / 100, horizon + 300 * f / 100);
    ctx.lineTo(CX + X * f / 6000, horizon + 300 * f / 6000);
    ctx.stroke();
  }
  const off = (u * speed) % 200;
  for (let z = 6000; z > 100; z -= 200) {
    const Z = z - off; if (Z < 100) continue;
    const y = horizon + 300 * f / Z;
    ctx.globalAlpha = a * clamp(1 - Z / 6000) ;
    ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke();
  }
  ctx.restore();
  const g = ctx.createLinearGradient(0, horizon - 40, 0, horizon + 120);
  g.addColorStop(0, 'rgba(3,5,11,0)'); g.addColorStop(.4, hexA(color, .08 * a)); g.addColorStop(1, 'rgba(3,5,11,0)');
  ctx.fillStyle = g; ctx.fillRect(0, horizon - 40, W, 160);
}
// 漂浮尘埃
function dust(u, n = 140, a = .6, color = C.cyan) {
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  for (let i = 0; i < n; i++) {
    const x = (rnd(i) * W + u * (10 + rnd(i + 9) * 30)) % W;
    const y = (rnd(i + 3) * H - u * (6 + rnd(i + 5) * 14) + H * 4) % H;
    const s = .6 + rnd(i + 7) * 2.2;
    const tw = .5 + .5 * Math.sin(u * 2 + i);
    ctx.globalAlpha = a * (.3 + .7 * tw) * rnd(i + 11);
    ctx.fillStyle = i % 5 === 0 ? C.violet : color;
    ctx.beginPath(); ctx.arc(x, y, s, 0, 7); ctx.fill();
  }
  ctx.restore();
}

// ---------- 品牌 Logo：等轴立方体 ----------
function logo(x, y, s, p = 1, glow = 1, rot = 0) {
  ctx.save(); ctx.translate(x, y); ctx.rotate(rot);
  const pts = [];
  for (let i = 0; i < 6; i++) { const a = -Math.PI / 2 + i * Math.PI / 3; pts.push([Math.cos(a) * s, Math.sin(a) * s]); }
  const segs = [[pts[0], pts[1]], [pts[1], pts[2]], [pts[2], pts[3]], [pts[3], pts[4]], [pts[4], pts[5]], [pts[5], pts[0]],
    [[0, 0], pts[1]], [[0, 0], pts[3]], [[0, 0], pts[5]]];
  // 面
  const faceA = E.outCubic(prog(p, .55, 1));
  if (faceA > 0) {
    const faces = [[[0, 0], pts[5], pts[0], pts[1]], [[0, 0], pts[1], pts[2], pts[3]], [[0, 0], pts[3], pts[4], pts[5]]];
    const cols = [[C.cyan, .30], [C.blue, .22], [C.violet, .26]];
    faces.forEach((f, i) => {
      ctx.beginPath(); f.forEach((q, j) => j ? ctx.lineTo(q[0], q[1]) : ctx.moveTo(q[0], q[1])); ctx.closePath();
      ctx.fillStyle = hexA(cols[i][0], cols[i][1] * faceA); ctx.fill();
    });
  }
  const g = ctx.createLinearGradient(-s, -s, s, s);
  g.addColorStop(0, C.cyan); g.addColorStop(.5, C.blue); g.addColorStop(1, C.violet);
  ctx.strokeStyle = g; ctx.lineWidth = Math.max(2, s * .06); ctx.lineCap = 'round'; ctx.lineJoin = 'round';
  ctx.shadowColor = C.cyan; ctx.shadowBlur = 24 * glow;
  segs.forEach((sg, i) => {
    const q = E.outCubic(prog(p, i * .06, i * .06 + .45));
    if (q <= 0) return;
    ctx.beginPath(); ctx.moveTo(sg[0][0], sg[0][1]);
    ctx.lineTo(lerp(sg[0][0], sg[1][0], q), lerp(sg[0][1], sg[1][1], q)); ctx.stroke();
  });
  ctx.restore();
  if (p > .8) glowDot(x, y, s * 1.2, C.cyan, .35 * glow * E.outCubic(prog(p, .8, 1)));
}

// ---------- 光标 ----------
function cursor(x, y, a = 1, press = 0) {
  ctx.save(); ctx.globalAlpha = a; ctx.translate(x, y); ctx.scale(1 - press * .15, 1 - press * .15);
  ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, 30); ctx.lineTo(8, 23); ctx.lineTo(14, 36); ctx.lineTo(19, 34);
  ctx.lineTo(13, 21); ctx.lineTo(23, 21); ctx.closePath();
  ctx.fillStyle = '#fff'; ctx.shadowColor = 'rgba(0,0,0,.6)'; ctx.shadowBlur = 8; ctx.fill();
  ctx.lineWidth = 1.5; ctx.strokeStyle = '#0a1020'; ctx.stroke();
  ctx.restore();
  if (press > 0) {
    ctx.save(); ctx.globalAlpha = press * a; ctx.strokeStyle = C.cyan; ctx.lineWidth = 2;
    ctx.beginPath(); ctx.arc(x, y, 18 + (1 - press) * 20, 0, 7); ctx.stroke(); ctx.restore();
  }
}

// 场景标题（眉标 + 大标题 + 副标题），底部居中
function headline(u, t0, t1, eyebrow, title, sub, opt = {}) {
  const y = opt.y || 905;
  const a = env(u, t0, t1, .3, .35);
  if (a <= 0) return;
  ctx.save(); ctx.globalAlpha = a;
  if (eyebrow) txt(eyebrow, CX, y - 64, { size: 20, weight: 500, color: C.cyan, u: u - t0, spacing: 8, stagger: .015, blur: 6 });
  txt(title, CX, y, { size: opt.size || 60, weight: 700, u: u - t0 - .08, stagger: .03, glow: 18, grad: ['#ffffff', '#bfefff', '#ffffff'] });
  if (sub) txt(sub, CX, y + 62, { size: 26, weight: 400, color: 'rgba(200,225,255,.85)', u: u - t0 - .35, stagger: .012, spacing: 2, blur: 8 });
  ctx.restore();
}

// =====================================================================
// 场景 1：开场 0–6
// =====================================================================
function starfield(u, travel, n = 900, warp = 0, color = '#bfe8ff') {
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  const f = 600;
  for (let i = 0; i < n; i++) {
    const x0 = (rnd(i) - .5) * 4000, y0 = (rnd(i + 1) - .5) * 2400;
    const depth = 2000;
    const z = ((rnd(i + 2) * depth - travel) % depth + depth) % depth + 20;
    const sx = CX + x0 * f / z, sy = CY + y0 * f / z;
    if (sx < -50 || sx > W + 50 || sy < -50 || sy > H + 50) continue;
    const s = clamp(f / z * 1.6, .3, 5);
    const a = clamp(1 - z / depth) * (.4 + .6 * rnd(i + 4));
    ctx.globalAlpha = a;
    if (warp > .01) {
      const z2 = z + warp * 260;
      const ex = CX + x0 * f / z2, ey = CY + y0 * f / z2;
      ctx.strokeStyle = i % 7 === 0 ? C.cyan : color; ctx.lineWidth = s;
      ctx.beginPath(); ctx.moveTo(ex, ey); ctx.lineTo(sx, sy); ctx.stroke();
    } else {
      ctx.fillStyle = i % 7 === 0 ? C.cyan : color;
      ctx.beginPath(); ctx.arc(sx, sy, s, 0, 7); ctx.fill();
    }
  }
  ctx.restore();
}
function scene1(u) {
  background(u, C.blue, C.violet, .5 + u * .05);
  const travel = 90 * u + 2600 * E.inCubic(prog(u, 4.6, 6));
  starfield(u, travel, 1000, E.inCubic(prog(u, 4.4, 6)) * 3);
  // 中心水平光线
  const lp = E.outExpo(prog(u, .3, 1.6));
  const la = env(u, .3, 6, .3, 1.2);
  ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.globalAlpha = la;
  const lw = 900 * lp;
  let g = ctx.createLinearGradient(CX - lw, 0, CX + lw, 0);
  g.addColorStop(0, 'rgba(61,242,255,0)'); g.addColorStop(.5, 'rgba(200,250,255,0.9)'); g.addColorStop(1, 'rgba(61,242,255,0)');
  ctx.fillStyle = g; ctx.fillRect(CX - lw, CY + 70, lw * 2, 2);
  ctx.restore();
  glowDot(CX, CY + 71, 260 * lp, C.cyan, .35 * la);
  txt('每一家企业', CX, CY - 10, { size: 64, weight: 300, u: u - 1.0, stagger: .09, dur: .9, outAt: 2.6, spacing: 18, glow: 20, blur: 18 });
  txt('都值得拥有一套自己的系统', CX, CY - 10, { size: 64, weight: 600, u: u - 3.1, stagger: .05, dur: .7, outAt: 2.3, outDur: .3, spacing: 6, glow: 24, blur: 18, grad: ['#ffffff', '#a8f4ff', '#ffffff'] });
}

// =====================================================================
// 场景 2：痛点 6–12
// =====================================================================
const PAINS = [
  ['Excel 表格 ×37', '版本混乱'], ['纸质审批单', '签字找不到人'], ['微信群接龙', '数据全靠拼'], ['重复录入', '一份数据录三遍'],
  ['开发排期 3 个月', '需求等不起'], ['外包定制', '改一处等一周'], ['报表加班做', '月底通宵'], ['系统孤岛', '各管各的'],
];
function scene2(u) {
  background(u, C.red, '#5a1020', .7);
  const suck = E.inExpo(prog(u, 5.0, 6));
  ctx.save();
  const sh = (1 - suck) * 2 + suck * 12;
  ctx.translate((rnd(Math.floor(u * 30)) - .5) * sh, (rnd(Math.floor(u * 30) + 3) - .5) * sh);
  // 背景表格网格
  ctx.save(); ctx.globalAlpha = .12 * (1 - suck); ctx.strokeStyle = C.red; ctx.lineWidth = 1;
  for (let x = 0; x < W; x += 80) { ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, H); ctx.stroke(); }
  for (let y = 0; y < H; y += 40) { ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(W, y); ctx.stroke(); }
  ctx.restore();
  PAINS.forEach((p, i) => {
    const appear = E.outBack(prog(u, .15 + i * .32, .65 + i * .32));
    if (appear <= 0) return;
    const bx = 200 + (i % 4) * 440 + (rnd(i + 20) - .5) * 120;
    const by = 215 + Math.floor(i / 4) * 620 + (rnd(i + 30) - .5) * 70;
    const drift = Math.sin(u * .9 + i) * 14;
    const rot = (rnd(i + 40) - .5) * .25 + Math.sin(u * .7 + i) * .03;
    const x = lerp(bx, CX, suck), y = lerp(by + drift, CY, suck);
    ctx.save(); ctx.translate(x, y); ctx.rotate(rot + suck * (i % 2 ? 2 : -2)); ctx.scale(appear * (1 - suck * .9), appear * (1 - suck * .9));
    ctx.globalAlpha = clamp(appear) * (1 - suck * .6);
    rr(-170, -62, 340, 124, 12);
    ctx.fillStyle = 'rgba(40,12,20,0.85)'; ctx.fill(); ctx.strokeStyle = 'rgba(255,80,100,0.55)'; ctx.lineWidth = 1.5; ctx.stroke();
    label(p[0], -140, -18, 30, '#ffd5da', 'left', 700);
    label(p[1], -140, 24, 22, 'rgba(255,150,160,.85)', 'left', 400);
    ctx.fillStyle = C.red; ctx.beginPath(); ctx.arc(140, -18, 7, 0, 7); ctx.fill();
    ctx.restore();
  });
  ctx.restore();
  // 故障切片
  const gl = (Math.sin(u * 23) > .7 ? 1 : 0) * (1 - suck) + (u > 2.8 && u < 3.0 ? 1 : 0);
  if (gl > 0) {
    for (let k = 0; k < 6; k++) {
      const sy = rnd(Math.floor(u * 20) + k) * H, sh2 = 8 + rnd(k + Math.floor(u * 20)) * 40;
      const dx = (rnd(k * 3 + Math.floor(u * 20)) - .5) * 80;
      ctx.drawImage(cv, 0, sy, W, sh2, dx, sy, W, sh2);
    }
  }
  // 标题
  const a = env(u, 1.4, 5.4, .3, .4);
  if (a > 0) {
    ctx.save(); ctx.globalAlpha = a;
    rr(CX - 560, CY - 60, 1120, 120, 8); ctx.fillStyle = 'rgba(5,6,12,0.75)'; ctx.fill();
    const amt = 4 + 6 * Math.abs(Math.sin(u * 9));
    rgbSplit('流程靠喊 · 数据靠拼 · 系统靠等', CX, CY, 58, 800, amt, .9);
    label('流程靠喊 · 数据靠拼 · 系统靠等', CX, CY, 58, '#fff', 'center', 800, .85);
    ctx.restore();
  }
  // 吸入光点
  if (suck > 0) glowDot(CX, CY, 400 * suck, '#ffffff', suck);
}

// =====================================================================
// 场景 3：品牌 12–20
// =====================================================================
function scene3(u) {
  background(u, C.blue, C.violet, 1.2);
  const ring = E.outExpo(prog(u, 0, 1.6));
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  for (let k = 0; k < 3; k++) {
    const rp = E.outExpo(prog(u, k * .12, 1.8 + k * .3));
    ctx.globalAlpha = (1 - rp) * .9; ctx.strokeStyle = k === 1 ? C.violet : C.cyan; ctx.lineWidth = 6 * (1 - rp) + 1;
    ctx.beginPath(); ctx.ellipse(CX, CY - 40, 1300 * rp, 1300 * rp * .42, 0, 0, 7); ctx.stroke();
  }
  ctx.restore();
  dust(u, 160, .7);
  // 环绕粒子
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  for (let i = 0; i < 260; i++) {
    const r = 260 + rnd(i) * 420, ang = rnd(i + 1) * 7 + u * (.15 + rnd(i + 2) * .25) * (i % 2 ? 1 : -1);
    const x = CX + Math.cos(ang) * r * lerp(2.2, 1, ring), y = CY - 40 + Math.sin(ang) * r * .32 * lerp(2.2, 1, ring);
    ctx.globalAlpha = .6 * ring * rnd(i + 3); ctx.fillStyle = i % 3 ? C.cyan : C.violet;
    ctx.beginPath(); ctx.arc(x, y, .8 + rnd(i + 4) * 2, 0, 7); ctx.fill();
  }
  ctx.restore();
  const push = 1 + u * .012;
  ctx.save(); ctx.translate(CX, CY); ctx.scale(push, push); ctx.translate(-CX, -CY);
  logo(CX, CY - 150, 92, prog(u, .2, 2.0), 1 + .3 * Math.sin(u * 3));
  // 主标题
  txt('津点云', CX, CY + 40, { size: 150, weight: 800, u: u - 1.2, stagger: .14, dur: .9, spacing: 40, glow: 40, blur: 30, grad: ['#e8fbff', '#7fe9ff', '#9d8bff', '#ffffff'] });
  // 扫光
  const sw = prog(u, 2.4, 3.6);
  if (sw > 0 && sw < 1) {
    ctx.save(); ctx.globalCompositeOperation = 'lighter';
    const sx = lerp(CX - 400, CX + 400, E.inOutCubic(sw));
    const g = ctx.createLinearGradient(sx - 80, 0, sx + 80, 0);
    g.addColorStop(0, 'rgba(255,255,255,0)'); g.addColorStop(.5, 'rgba(255,255,255,0.55)'); g.addColorStop(1, 'rgba(255,255,255,0)');
    ctx.fillStyle = g; ctx.translate(sx, CY + 40); ctx.rotate(.3); ctx.fillRect(-80, -110, 160, 220);
    ctx.restore();
  }
  txt('AI 低代码平台', CX, CY + 160, { size: 40, weight: 300, u: u - 2.2, stagger: .06, spacing: 22, color: '#cfeaff', blur: 10 });
  txt('JINDIANYUN · AI LOW-CODE PLATFORM', CX, CY + 220, { size: 16, weight: 500, u: u - 2.8, stagger: .012, spacing: 7, color: hexA(C.cyan, .8), blur: 6 });
  ctx.restore();
  // 出场
  const o = E.inCubic(prog(u, 7.4, 8));
  if (o > 0) { ctx.fillStyle = `rgba(3,5,11,${o})`; ctx.fillRect(0, 0, W, H); }
}

// =====================================================================
// 真实页面素材（capture.py 从本地原型截取）
// =====================================================================
const IMG = {};
const SHOT_NAMES = ['form0', 'form1', 'form2', 'form3', 'form4', 'form5', 'form6', 'form7', 'form8', 'form_preview',
  'flow0', 'flow1_menu', 'flow1', 'flow2_menu', 'flow2', 'flow3_menu', 'flow3'];
window.ASSETS_READY = Promise.all(SHOT_NAMES.concat(window.EXTRA_SHOTS || []).map(n => new Promise(res => {
  const im = new Image(); im.onload = res; im.onerror = res; im.src = (window.SHOT_DIR || 'shots/') + n + '.png'; IMG[n] = im;
})));

// 相机：页面坐标 (px,py) → 屏幕坐标
function makeCam(cx, cy, zoom, base = .8, sx = CX, sy = CY - 10) {
  const k = base * zoom;
  return { k, map: (px, py) => [sx + (px - cx) * k, sy + (py - cy) * k] };
}
// 浏览器窗口：外框 + 标题栏 + 页面截图（可叠加第二张图做交叉淡化）
function browserWindow(cam, img, img2 = null, mix = 0, title = TITLE_DEFAULT, alpha = 1) {
  const [x0, y0] = cam.map(0, 0);
  const w = 1920 * cam.k, h = 1080 * cam.k, bar = 44 * cam.k;
  ctx.save(); ctx.globalAlpha *= alpha;
  // 外发光 + 投影
  ctx.save(); ctx.shadowColor = hexA(C.blue, .55); ctx.shadowBlur = 90;
  rr(x0, y0 - bar, w, h + bar, 14 * cam.k); ctx.fillStyle = '#0d1426'; ctx.fill(); ctx.restore();
  // 标题栏
  rr(x0, y0 - bar, w, h + bar, 14 * cam.k); ctx.save(); ctx.clip();
  const g = ctx.createLinearGradient(0, y0 - bar, 0, y0); g.addColorStop(0, '#2a3146'); g.addColorStop(1, '#1d2335');
  ctx.fillStyle = g; ctx.fillRect(x0, y0 - bar, w, bar);
  ['#ff5f57', '#febc2e', '#28c840'].forEach((c, i) => { ctx.fillStyle = c; ctx.beginPath(); ctx.arc(x0 + (26 + i * 22) * cam.k, y0 - bar / 2, 6.5 * cam.k, 0, 7); ctx.fill(); });
  rr(x0 + w * .3, y0 - bar * .78, w * .4, bar * .56, bar * .28); ctx.fillStyle = 'rgba(255,255,255,.08)'; ctx.fill();
  label('🔒  ' + title, x0 + w / 2, y0 - bar / 2, 15 * cam.k, 'rgba(220,230,255,.85)', 'center', 500);
  // 页面
  if (img && img.width) ctx.drawImage(img, x0, y0, w, h);
  if (img2 && img2.width && mix > 0) { ctx.globalAlpha = alpha * mix; ctx.drawImage(img2, x0, y0, w, h); ctx.globalAlpha = alpha; }
  ctx.restore();
  rr(x0, y0 - bar, w, h + bar, 14 * cam.k); ctx.strokeStyle = 'rgba(160,200,255,.35)'; ctx.lineWidth = 1.2; ctx.stroke();
  // 玻璃反光
  ctx.save(); rr(x0, y0 - bar, w, h + bar, 14 * cam.k); ctx.clip(); ctx.globalCompositeOperation = 'lighter';
  const rg = ctx.createLinearGradient(x0, y0, x0 + w * .5, y0 + h);
  rg.addColorStop(0, 'rgba(255,255,255,0.05)'); rg.addColorStop(.5, 'rgba(255,255,255,0)'); ctx.fillStyle = rg; ctx.fillRect(x0, y0 - bar, w, h + bar);
  ctx.restore();
  ctx.restore();
}
// 拖拽中的组件（仿 SortableJS 拖拽态的组件库按钮）
function dragGhost(x, y, w, h, text, k, tilt) {
  ctx.save(); ctx.translate(x, y); ctx.rotate(tilt); ctx.scale(1.06, 1.06);
  ctx.shadowColor = 'rgba(47,107,255,.45)'; ctx.shadowBlur = 26 * k; ctx.shadowOffsetY = 8 * k;
  rr(-w / 2, -h / 2, w, h, 6 * k); ctx.fillStyle = '#ffffff'; ctx.fill(); ctx.shadowBlur = 0; ctx.shadowOffsetY = 0;
  ctx.lineWidth = 1.6; ctx.strokeStyle = '#2f6bff'; ctx.stroke();
  rr(-w / 2, -h / 2, w, h, 6 * k); ctx.fillStyle = 'rgba(47,107,255,.08)'; ctx.fill();
  label(text, 0, 0, 13 * k, '#2f6bff', 'center', 600);
  ctx.restore();
}
function dropSlot(x, y, w, h, k, a) {
  ctx.save(); ctx.globalAlpha *= a; ctx.setLineDash([6 * k, 5 * k]); ctx.lineWidth = 1.5;
  rr(x, y, w, h, 8 * k); ctx.fillStyle = 'rgba(47,107,255,.07)'; ctx.fill(); ctx.strokeStyle = 'rgba(47,107,255,.8)'; ctx.stroke();
  ctx.restore();
}
function clickRipple(x, y, p, color = '#2f6bff') {
  if (p <= 0 || p >= 1) return;
  ctx.save(); ctx.globalAlpha = 1 - p; ctx.strokeStyle = color; ctx.lineWidth = 3;
  ctx.beginPath(); ctx.arc(x, y, 8 + p * 34, 0, 7); ctx.stroke();
  ctx.fillStyle = hexA(C.cyan, .25 * (1 - p)); ctx.fill(); ctx.restore();
}
const center = r => [r[0] + r[2] / 2, r[1] + r[3] / 2];
function smoothPath(a, b, p, lift = 0) {
  const e = E.inOutCubic(p);
  return [lerp(a[0], b[0], e), lerp(a[1], b[1], e) - Math.sin(e * Math.PI) * lift];
}
function darkStage(u, tint = C.blue) {
  background(u, tint, C.violet, .9);
  gridFloor(u, .22, C.cyan, 40, 860);
  dust(u, 90, .45);
}

// =====================================================================
// 场景 4：真实表单设计器拖拽 20–30
// =====================================================================
const FD_T0 = .9, FD_STEP = .9;
function scene4(u) {
  darkStage(u);
  const S = window.SHOTS.form;
  const n = S.length;
  const tEnd = FD_T0 + n * FD_STEP;
  // 当前步骤
  const si = clamp(Math.floor((u - FD_T0) / FD_STEP), -1, n);
  const su = u - FD_T0 - si * FD_STEP;
  // 相机
  const zIn = E.inOutCubic(prog(u, .3, 1.3));
  const zPrev = E.inOutCubic(prog(u, tEnd + .5, tEnd + 1.2));
  let cx = lerp(960, 760, zIn), cy = lerp(540, 470, zIn), zoom = lerp(.92, 1.32, zIn);
  cx = lerp(cx, 960, zPrev); cy = lerp(cy, 470, zPrev); zoom = lerp(zoom, 1.12, zPrev);
  const rise = E.outCubic(prog(u, 0, .9));
  const cam = makeCam(cx, cy + (1 - rise) * 260, zoom * lerp(.85, 1, rise));
  // 底图
  let base, next = null, mix = 0;
  if (u < tEnd + .2) {
    const k = clamp(si, 0, n);
    base = IMG['form' + (si < 0 ? 0 : k)];
    if (si >= 0 && si < n) { // 落下瞬间交叉淡化
      const dp = prog(su, .72, .84);
      if (dp > 0) { next = IMG['form' + (si + 1)]; mix = dp; }
    }
  } else {
    base = IMG.form8; next = IMG.form_preview; mix = E.outCubic(prog(u, tEnd + .55, tEnd + .8));
  }
  browserWindow(cam, base, next, mix, TITLE_PREFIX + '表单设计器', rise);
  // 拖拽动画
  if (si >= 0 && si < n) {
    const st = S[si];
    const prevDrop = si > 0 ? center(S[si - 1].dst) : [1100, 820];
    const src = center(st.src), dst = [st.dst[0] + st.dst[2] / 2, st.dst[1] + 22];
    let cur, ghost = null, press = 0;
    if (su < .22) cur = smoothPath(prevDrop, src, su / .22);
    else if (su < .3) { cur = src; press = prog(su, .22, .3); }
    else if (su < .72) { const p = prog(su, .3, .72); cur = smoothPath(src, dst, p, 70); ghost = cur; press = 1; }
    else { cur = dst; press = 1 - prog(su, .72, .85); }
    const [cxs, cys] = cam.map(...cur);
    // 落点虚线占位
    const slotA = prog(su, .45, .6) * (1 - prog(su, .72, .76));
    if (slotA > 0) { const [dx, dy] = cam.map(st.dst[0], st.dst[1]); dropSlot(dx, dy, st.dst[2] * cam.k, Math.min(st.dst[3], 90) * cam.k, cam.k, slotA); }
    if (ghost) {
      const tilt = Math.sin(prog(su, .3, .72) * Math.PI) * .06;
      dragGhost(cxs + 6 * cam.k, cys + 2 * cam.k, st.src[2] * cam.k, st.src[3] * cam.k, st.ctrl, cam.k, tilt);
    }
    // 落下光圈
    const lp = prog(su, .72, 1.1);
    if (lp > 0 && lp < 1) {
      const [dx, dy] = cam.map(st.dst[0], st.dst[1]);
      ctx.save(); ctx.globalAlpha = (1 - lp) * .9; ctx.strokeStyle = '#2f6bff'; ctx.lineWidth = 3;
      rr(dx - lp * 10, dy - lp * 10, st.dst[2] * cam.k + lp * 20, st.dst[3] * cam.k + lp * 20, 10); ctx.stroke(); ctx.restore();
      glowDot(dx + st.dst[2] * cam.k / 2, dy + st.dst[3] * cam.k / 2, 160 * cam.k, C.cyan, .35 * (1 - lp));
    }
    cursor(cxs, cys, 1, clamp(press) * .6);
  } else if (si >= n) {
    // 去点「预览」
    const pv = center(window.SHOTS.previewBtn);
    const p = prog(u, tEnd, tEnd + .45);
    const cur = smoothPath(center(S[n - 1].dst), pv, p);
    const [x, y] = cam.map(...cur);
    const cp = prog(u, tEnd + .45, tEnd + .9);
    if (u < tEnd + .9) { cursor(x, y, 1 - prog(u, tEnd + .7, tEnd + .9), Math.sin(cp * Math.PI) * .6); clickRipple(x, y, cp); }
  }
  // 计数徽标
  const added = clamp(si + (su > .75 ? 1 : 0), 0, n);
  const ba = env(u, 1.0, tEnd + .4, .3, .3);
  if (ba > 0) {
    ctx.save(); ctx.globalAlpha = ba;
    ctx.translate(0, BADGE_DY);
    rr(110, 120, 250, 64, 32); ctx.fillStyle = 'rgba(8,14,30,.78)'; ctx.fill(); ctx.strokeStyle = hexA(C.cyan, .6); ctx.lineWidth = 1.5; ctx.stroke();
    label('已添加字段', 140, 152, 20, 'rgba(200,225,255,.85)', 'left', 500);
    label(String(added), 330, 152, 30, C.cyan, 'right', 800);
    ctx.restore();
  }
  capt('form1', [u, 1.3, tEnd + .35, '01 · 零代码搭建', '拖一拖，表单就搭好了', '22 种字段 · 拖拽或双击添加 · 实时生效'], captionPill);
  capt('form2', [u, tEnd + .5, 10, null, '所见即所得，马上就能填', '一键预览 · 手机电脑同一套表单'], captionPill);
}
// 亮色页面上的字幕：深色胶囊底
function captionPill(u, t0, t1, eyebrow, title, sub, y = 952) {
  const a = env(u, t0, t1, .3, .3);
  if (a <= 0) return;
  ctx.save(); ctx.globalAlpha = a;
  ctx.font = font(50, 700); const tw = ctx.measureText(title).width;
  const w = Math.max(tw + 140, 760), h = sub ? 128 : 92;
  const top = y - 50;
  ctx.shadowColor = 'rgba(0,0,0,.6)'; ctx.shadowBlur = 40;
  rr(CX - w / 2, top, w, h, 22); ctx.fillStyle = 'rgba(6,10,24,.86)'; ctx.fill(); ctx.shadowBlur = 0;
  ctx.strokeStyle = hexA(C.cyan, .45); ctx.lineWidth = 1.5; ctx.stroke();
  if (eyebrow) {
    ctx.font = font(16, 600); const ew = ctx.measureText(eyebrow).width + 40;
    rr(CX - ew / 2, top - 16, ew, 32, 16); ctx.fillStyle = C.blue; ctx.fill();
    label(eyebrow, CX, top, 16, '#fff', 'center', 600);
  }
  txt(title, CX, top + 46, { size: 50, weight: 700, u: u - t0, stagger: .025, glow: 14, grad: ['#ffffff', '#bfefff', '#ffffff'] });
  if (sub) txt(sub, CX, top + 98, { size: 22, weight: 400, u: u - t0 - .25, stagger: .01, spacing: 2, color: 'rgba(200,225,255,.85)', blur: 6 });
  ctx.restore();
}

// =====================================================================
// 场景 4b：真实审批流设计器 30–38
// =====================================================================
const FL_T0 = .7, FL_STEP = 1.6;
function sceneFlow(u) {
  darkStage(u, C.violet);
  const S = window.SHOTS.flow;
  const n = S.length;
  const tEnd = FL_T0 + n * FL_STEP;
  const si = clamp(Math.floor((u - FL_T0) / FL_STEP), -1, n);
  const su = u - FL_T0 - si * FL_STEP;
  const zIn = E.inOutCubic(prog(u, .2, 1.1)), zOut = E.inOutCubic(prog(u, tEnd + .1, tEnd + 1.2));
  const FOC = [330, 420, 540];
  const fi = clamp(si, 0, n - 1);
  const fy = si >= 1 && si < n ? lerp(FOC[fi - 1], FOC[fi], E.inOutCubic(prog(su, 0, .45))) : FOC[fi];
  let cx = lerp(960, 1000, zIn), cy = lerp(540, fy, zIn), zoom = lerp(.95, 1.5, zIn);
  cx = lerp(cx, 1000, zOut); cy = lerp(cy, 520, zOut); zoom = lerp(zoom, 1.05, zOut);
  const rise = E.outCubic(prog(u, 0, .7));
  const cam = makeCam(cx, cy + (1 - rise) * 200, zoom);
  let base, next = null, mix = 0;
  if (si < 0) base = IMG.flow0;
  else if (si >= n) base = IMG['flow' + n];
  else {
    const prev = si === 0 ? IMG.flow0 : IMG['flow' + si];
    const menu = IMG['flow' + (si + 1) + '_menu'], done = IMG['flow' + (si + 1)];
    if (su < .5) base = prev;
    else if (su < 1.05) { base = prev; next = menu; mix = prog(su, .5, .58); }
    else { base = menu; next = done; mix = prog(su, 1.05, 1.18); }
  }
  browserWindow(cam, base, next, mix, TITLE_PREFIX + '审批流设计', rise);
  if (si >= 0 && si < n) {
    const st = S[si];
    const prevPt = si > 0 ? center(S[si - 1].item) : [1300, 700];
    const plus = center(st.plus), item = [st.item[0] + 50, st.item[1] + st.item[3] / 2];
    let cur, press = 0;
    if (su < .45) cur = smoothPath(prevPt, plus, su / .45);
    else if (su < .62) { cur = plus; press = Math.sin(prog(su, .45, .6) * Math.PI); }
    else if (su < .98) cur = smoothPath(plus, item, prog(su, .62, .98));
    else { cur = item; press = Math.sin(prog(su, .98, 1.12) * Math.PI); }
    const [x, y] = cam.map(...cur);
    const [px, py] = cam.map(...plus), [ix, iy] = cam.map(...item);
    clickRipple(px, py, prog(su, .5, .9));
    clickRipple(ix, iy, prog(su, 1.03, 1.4), C.violet);
    const np = prog(su, 1.1, 1.6);
    if (np > 0 && np < 1) glowDot(cam.map(960, st.plus[1] + 60)[0], cam.map(960, st.plus[1] + 60)[1], 260 * cam.k, C.gold, .4 * (1 - np));
    cursor(x, y, 1, press * .6);
  }
  // 步骤提示
  const tags = ['添加审核节点 · 部门负责人', '再加一级 · 安全员复核', '条件分支 · 按隐患等级分流'];
  if (si >= 0 && si < n) {
    const ta = env(su, .1, FL_STEP, .2, .25);
    ctx.save(); ctx.globalAlpha = ta;
    ctx.translate(0, BADGE_DY);
    rr(120, 130, 430, 60, 30); ctx.fillStyle = 'rgba(8,14,30,.82)'; ctx.fill(); ctx.strokeStyle = hexA(C.violet, .7); ctx.lineWidth = 1.5; ctx.stroke();
    label(String(si + 1), 152, 160, 22, C.violet, 'center', 800);
    label(tags[si], 180, 160, 20, '#fff', 'left', 600);
    ctx.restore();
  }
  capt('flow', [u, .9, 8, '02 · 审批流程', '点一点，审批流就配好了', '审核节点 · 会签或签 · 条件分支 · 抄送'], captionPill);
}

// =====================================================================
// 场景 5：AI 生成 38–50
// =====================================================================
const PROMPT = '帮我搭一套工厂安全隐患排查系统，要有整改审批和月度看板';
const MODS = [
  ['隐患登记', ['隐患等级', '所在区域', '现场照片']],
  ['整改通知', ['责任人', '整改期限', '整改措施']],
  ['复查验收', ['复查结果', '验收签名', '复查照片']],
  ['统计看板', ['整改率', '区域分布', '月度趋势']],
];
const STAGES = ['理解需求', '澄清问题', '生成目录', '设计字段', '审批流程', '打印与看板', '预检 · 发布'];
function bezier(x0, y0, x1, y1, p) {
  const my = (y0 + y1) / 2;
  ctx.beginPath(); ctx.moveTo(x0, y0);
  // 分段近似部分贝塞尔
  const N = 30;
  for (let k = 1; k <= N * p; k++) {
    const t = k / N;
    const x = Math.pow(1 - t, 3) * x0 + 3 * Math.pow(1 - t, 2) * t * x0 + 3 * (1 - t) * t * t * x1 + t * t * t * x1;
    const y = Math.pow(1 - t, 3) * y0 + 3 * Math.pow(1 - t, 2) * t * my + 3 * (1 - t) * t * t * my + t * t * t * y1;
    ctx.lineTo(x, y);
  }
  ctx.stroke();
}
function bezPt(x0, y0, x1, y1, t) {
  const my = (y0 + y1) / 2;
  return [Math.pow(1 - t, 3) * x0 + 3 * Math.pow(1 - t, 2) * t * x0 + 3 * (1 - t) * t * t * x1 + t * t * t * x1,
    Math.pow(1 - t, 3) * y0 + 3 * Math.pow(1 - t, 2) * t * my + 3 * (1 - t) * t * t * my + t * t * t * y1];
}
function scene5(u) {
  background(u, C.violet, C.blue, 1);
  dust(u, 120, .5, C.violet);
  const send = 3.2;
  const sp = E.inOutCubic(prog(u, send, send + .6));
  // 输入框
  const bw = lerp(1160, 900, sp), bh = lerp(130, 84, sp);
  const bx = CX - bw / 2, by = lerp(CY - 65, 130, sp);
  const bA = E.outCubic(prog(u, 0, .5)) * (1 - .25 * E.outCubic(prog(u, 9.5, 10.2)));
  ctx.save(); ctx.globalAlpha = bA;
  if (sp < 1) txt('AI 生成系统', CX, lerp(CY - 140, 60, sp), { size: 24, weight: 500, u: u, spacing: 10, color: C.cyan, alpha: 1 - sp });
  ctx.shadowColor = hexA(C.violet, .8); ctx.shadowBlur = 50;
  glass(bx, by, bw, bh, bh / 2, 1, C.violet);
  ctx.shadowBlur = 0;
  // 流动渐变边框
  const ang = u * 2;
  const gx = CX + Math.cos(ang) * bw / 2, gy = by + bh / 2 + Math.sin(ang) * bh / 2;
  const g = ctx.createRadialGradient(gx, gy, 0, gx, gy, 380);
  g.addColorStop(0, hexA(C.cyan, 1)); g.addColorStop(.5, hexA(C.violet, .6)); g.addColorStop(1, hexA(C.violet, .1));
  rr(bx, by, bw, bh, bh / 2); ctx.lineWidth = 2.5; ctx.strokeStyle = g; ctx.stroke();
  // 打字
  const n = Math.floor(clamp((u - .5) / 2.3) * [...PROMPT].length);
  const shown = [...PROMPT].slice(0, n).join('');
  const fs = lerp(34, 24, sp);
  ctx.font = font(fs, 500); ctx.textBaseline = 'middle'; ctx.fillStyle = '#fff';
  ctx.fillText(shown, bx + bh / 2 + 10, by + bh / 2);
  if (sp === 0 && Math.floor(u * 2.5) % 2 === 0) {
    const tw = ctx.measureText(shown).width;
    ctx.fillStyle = C.cyan; ctx.fillRect(bx + bh / 2 + 14 + tw, by + bh / 2 - fs * .6, 3, fs * 1.2);
  }
  // 发送按钮
  const bcx = bx + bw - bh / 2, bcy = by + bh / 2, br = bh * .34;
  const pr = prog(u, send - .15, send + .1);
  ctx.beginPath(); ctx.arc(bcx, bcy, br * (1 - .2 * Math.sin(pr * Math.PI)), 0, 7);
  const bg2 = ctx.createLinearGradient(bcx - br, bcy - br, bcx + br, bcy + br); bg2.addColorStop(0, C.cyan); bg2.addColorStop(1, C.violet);
  ctx.fillStyle = bg2; ctx.fill();
  ctx.strokeStyle = '#fff'; ctx.lineWidth = 3; ctx.beginPath();
  ctx.moveTo(bcx - br * .35, bcy); ctx.lineTo(bcx + br * .35, bcy); ctx.moveTo(bcx + br * .05, bcy - br * .32); ctx.lineTo(bcx + br * .37, bcy); ctx.lineTo(bcx + br * .05, bcy + br * .32); ctx.stroke();
  ctx.restore();
  // 冲击环
  const ip = prog(u, send, send + 1.2);
  if (ip > 0 && ip < 1) {
    ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.globalAlpha = 1 - ip; ctx.strokeStyle = C.cyan; ctx.lineWidth = 4 * (1 - ip) + 1;
    ctx.beginPath(); ctx.ellipse(CX, CY - 60, 1100 * E.outExpo(ip), 450 * E.outExpo(ip), 0, 0, 7); ctx.stroke(); ctx.restore();
  }
  // 系统树
  const T0 = send + .5;
  const zoomOut = E.inOutCubic(prog(u, 9.4, 10.4));
  ctx.save();
  ctx.translate(CX, 560); ctx.scale(1 - zoomOut * .12, 1 - zoomOut * .12); ctx.translate(-CX, -560);
  ctx.globalAlpha = 1 - zoomOut * .55;
  const root = [CX, 300];
  const rp = E.outBack(prog(u, T0, T0 + .5));
  if (rp > 0) {
    // 从输入框到根的光束
    const beam = prog(u, T0 - .2, T0 + .3);
    ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.strokeStyle = hexA(C.cyan, .8 * (1 - prog(u, T0 + .3, T0 + 1))); ctx.lineWidth = 3;
    ctx.beginPath(); ctx.moveTo(CX, 172); ctx.lineTo(CX, lerp(172, 270, beam)); ctx.stroke(); ctx.restore();
    ctx.save(); ctx.translate(...root); ctx.scale(rp, rp);
    ctx.shadowColor = C.violet; ctx.shadowBlur = 40;
    rr(-230, -38, 460, 76, 38);
    const g2 = ctx.createLinearGradient(-230, 0, 230, 0); g2.addColorStop(0, 'rgba(61,242,255,.55)'); g2.addColorStop(1, 'rgba(138,92,255,.65)');
    ctx.fillStyle = g2; ctx.fill(); ctx.shadowBlur = 0; ctx.strokeStyle = 'rgba(255,255,255,.6)'; ctx.lineWidth = 1.5; ctx.stroke();
    label('工厂安全隐患排查系统', 0, 0, 26, '#fff', 'center', 800);
    ctx.restore();
  }
  MODS.forEach((m, i) => {
    const t = T0 + .5 + i * .35;
    const mx = CX + (i - 1.5) * 345, my = 500;
    const lp = E.outCubic(prog(u, t - .2, t + .3));
    ctx.save(); ctx.globalCompositeOperation = 'lighter';
    ctx.strokeStyle = hexA(C.cyan, .55); ctx.lineWidth = 2;
    if (lp > 0) bezier(root[0], root[1] + 38, mx, my - 32, lp);
    if (lp >= 1) { const f = (u * .8 + i * .25) % 1; const [px, py] = bezPt(root[0], root[1] + 38, mx, my - 32, f); glowDot(px, py, 26, C.cyan, .9); }
    ctx.restore();
    const np = E.outBack(prog(u, t + .1, t + .5));
    if (np > 0) {
      ctx.save(); ctx.translate(mx, my); ctx.scale(np, np);
      glass(-140, -32, 280, 64, 32, 1, C.cyan);
      label(m[0], 0, 0, 22, '#fff', 'center', 700);
      ctx.restore();
    }
    m[1].forEach((leaf, j) => {
      const lt = t + 1.2 + j * .18 + i * .1;
      const lx = mx + (j - 1) * 112, ly = 660 + (j % 2) * 56;
      const l2 = E.outCubic(prog(u, lt - .2, lt + .25));
      ctx.save(); ctx.strokeStyle = hexA(C.violet, .5); ctx.lineWidth = 1.5;
      if (l2 > 0) bezier(mx, my + 32, lx, ly - 18, l2);
      ctx.restore();
      const lp2 = E.outBack(prog(u, lt, lt + .35));
      if (lp2 > .01) {
        ctx.save(); ctx.translate(lx, ly); ctx.scale(lp2, lp2);
        rr(-56, -18, 112, 36, 18); ctx.fillStyle = 'rgba(138,92,255,.25)'; ctx.fill(); ctx.strokeStyle = hexA(C.violet, .7); ctx.stroke();
        label(leaf, 0, 0, 15, '#e8e0ff', 'center', 500);
        ctx.restore();
        if (lp2 < 1 && lp2 > .01) glowDot(lx, ly, 60, C.violet, (1 - lp2) * .8);
      }
    });
  });
  // 左侧阶段
  STAGES.forEach((s, i) => {
    const st = T0 + i * .72;
    const a = E.outCubic(prog(u, st - .3, st));
    if (a <= 0) return;
    const done = u > st + .6;
    const y = 290 + i * 62;
    ctx.save(); ctx.globalAlpha *= a;
    ctx.beginPath(); ctx.arc(140, y, 14, 0, 7);
    ctx.fillStyle = done ? hexA(C.green, .9) : 'rgba(255,255,255,.08)'; ctx.fill();
    ctx.strokeStyle = done ? C.green : hexA(C.cyan, .7); ctx.lineWidth = 2; ctx.stroke();
    if (done) { ctx.strokeStyle = '#03140c'; ctx.lineWidth = 3; ctx.beginPath(); ctx.moveTo(133, y); ctx.lineTo(139, y + 6); ctx.lineTo(148, y - 6); ctx.stroke(); }
    else { ctx.strokeStyle = C.cyan; ctx.lineWidth = 2.5; ctx.beginPath(); ctx.arc(140, y, 14, u * 6, u * 6 + 2); ctx.stroke(); }
    label(s, 170, y, 19, done ? '#dfffee' : '#fff', 'left', 600);
    ctx.restore();
  });
  // 右侧进度环
  const pct = E.inOutSine(prog(u, T0, T0 + STAGES.length * .72));
  const ra = E.outCubic(prog(u, T0, T0 + .5));
  if (ra > 0) {
    ctx.save(); ctx.globalAlpha *= ra;
    const rx = 1740, ry = 480;
    ctx.lineWidth = 10; ctx.strokeStyle = 'rgba(255,255,255,.08)'; ctx.beginPath(); ctx.arc(rx, ry, 84, 0, 7); ctx.stroke();
    const g3 = ctx.createLinearGradient(rx - 84, ry - 84, rx + 84, ry + 84); g3.addColorStop(0, C.cyan); g3.addColorStop(1, C.violet);
    ctx.strokeStyle = g3; ctx.lineCap = 'round'; ctx.shadowColor = C.cyan; ctx.shadowBlur = 20;
    ctx.beginPath(); ctx.arc(rx, ry, 84, -Math.PI / 2, -Math.PI / 2 + pct * Math.PI * 2); ctx.stroke();
    ctx.shadowBlur = 0;
    label(Math.round(pct * 100) + '%', rx, ry - 6, 40, '#fff', 'center', 800);
    label(pct >= 1 ? '已发布' : '生成中', rx, ry + 32, 16, pct >= 1 ? C.green : hexA(C.cyan, .9), 'center', 500);
    ctx.restore();
  }
  ctx.restore();
  capt('ai', [u, 9.6, 12, '03 · AI 生成系统', '一句话，AI 生成整套系统', '生成后还能继续对话修改，差异同步', { y: 860, size: 76 }], headline);
}

// =====================================================================
// 场景 6：AI 问数 + 小工具 50–56
// =====================================================================
function scene6(u) {
  background(u, C.cyan, C.blue, .9);
  dust(u, 100, .5);
  const drift = u * 6;
  // 提问气泡
  const qa = E.outBack(prog(u, .1, .6));
  if (qa > 0) {
    ctx.save(); ctx.translate(300 - drift, 250); ctx.scale(qa, qa);
    glass(-10, -46, 600, 92, 46, 1, C.cyan);
    const q = '本月哪个车间隐患最多？';
    const nq = Math.floor(clamp((u - .3) / 1.0) * [...q].length);
    label([...q].slice(0, nq).join(''), 36, 0, 30, '#fff', 'left', 600);
    ctx.restore();
  }
  // 图表面板
  const pa = E.outCubic(prog(u, .9, 1.5));
  if (pa > 0) {
    ctx.save(); ctx.globalAlpha = pa; ctx.translate(-drift * .5, (1 - pa) * 40);
    const PX = 240, PY = 330, PW = 860, PH = 430;
    ctx.shadowColor = hexA(C.cyan, .4); ctx.shadowBlur = 40; glass(PX, PY, PW, PH, 18); ctx.shadowBlur = 0;
    label('AI 问数 · 各车间隐患数（本月）', PX + 30, PY + 36, 20, '#fff', 'left', 700);
    const vals = [12, 19, 41, 16, 9, 22];
    vals.forEach((v, i) => {
      const bp = E.outCubic(prog(u, 1.3 + i * .1, 2.1 + i * .1));
      const bh = v * 7 * bp, bx = PX + 70 + i * 128, by = PY + PH - 60;
      const hi = i === 2;
      const g = ctx.createLinearGradient(0, by, 0, by - bh);
      g.addColorStop(0, hi ? '#ff7a3d' : C.blue); g.addColorStop(1, hi ? C.gold : C.cyan);
      ctx.fillStyle = g; rr(bx, by - bh, 70, bh, 6); ctx.fill();
      if (hi && bp > .9) glowDot(bx + 35, by - bh, 120, C.gold, .6 * (.6 + .4 * Math.sin(u * 6)));
      label(Math.round(v * bp) + '', bx + 35, by - bh - 20, 18, hi ? C.gold : '#cfe', 'center', 700, bp);
      label(['一车间', '二车间', '三车间', '四车间', '五车间', '仓储区'][i], bx + 35, by + 24, 15, 'rgba(200,220,255,.7)', 'center');
    });
    ctx.restore();
  }
  // AI 回答
  const aa = E.outCubic(prog(u, 2.4, 2.9));
  if (aa > 0) {
    ctx.save(); ctx.globalAlpha = aa; ctx.translate(-drift * .5, 0);
    label('▶ 三车间隐患最多（41 项），主要集中在用电与消防，建议优先整改。', 270, 800, 20, hexA(C.gold, .95), 'left', 500);
    ctx.restore();
  }
  // KPI + 小工具卡片
  const KX = 1170 + drift * .4;
  [['整改率', 96.4, '%', C.green], ['平均整改时长', 2.6, ' 天', C.cyan]].forEach((k, i) => {
    const ka = E.outBack(prog(u, 1.6 + i * .2, 2.1 + i * .2));
    if (ka <= 0) return;
    ctx.save(); ctx.translate(KX + i * 270, 400); ctx.scale(ka, ka);
    glass(0, -70, 250, 140, 16, 1, k[3]);
    label(k[0], 22, -38, 17, 'rgba(200,225,255,.8)');
    const v = k[1] * E.outCubic(prog(u, 1.8, 3.2));
    label(v.toFixed(1) + k[2], 22, 18, 46, k[3], 'left', 800);
    ctx.restore();
  });
  const ta = E.outBack(prog(u, 2.2, 2.8));
  if (ta > 0) {
    ctx.save(); ctx.translate(KX + 260, 640); ctx.scale(ta, ta);
    glass(-260, -110, 520, 220, 16, 1, C.violet);
    label('AI 小工具 · 拍照识别', -236, -80, 18, '#fff', 'left', 700);
    rr(-236, -54, 180, 140, 8); ctx.fillStyle = 'rgba(255,255,255,.85)'; ctx.fill();
    ctx.fillStyle = '#8899aa'; for (let k = 0; k < 6; k++) ctx.fillRect(-222, -40 + k * 20, k % 2 ? 100 : 150, 6);
    const sl = ((u - 2.4) * .8) % 1;
    ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.fillStyle = hexA(C.cyan, .8); ctx.fillRect(-240, -54 + sl * 140, 188, 3);
    glowDot(-146, -54 + sl * 140, 90, C.cyan, .5); ctx.restore();
    ['隐患类型：用电', '位置：三车间 B 区', '等级：较大'].forEach((s, k) => {
      const sa = E.outCubic(prog(u, 3.0 + k * .3, 3.4 + k * .3));
      label('→ ' + s, -30, -30 + k * 44, 19, hexA(C.cyan, 1), 'left', 600, sa);
    });
    ctx.restore();
  }
  capt('insight', [u, 3.2, 6, '04 · AI 问数 · AI 小工具', '用说的查数据，用拍的录数据', null, { y: 950, size: 54 }], headline);
}

// =====================================================================
// 场景 8：合作伙伴生态 56–66
// =====================================================================
const PARTNERS = [
  ['软件服务商', '92 分 · 金牌伙伴', C.gold], ['硬件服务商', '88 分 · 响应迅速', C.cyan], ['实施顾问', '85 分 · 优质伙伴', C.green],
  ['渠道伙伴', '80 分 · 新晋伙伴', C.violet], ['行业专家', '90 分 · 优质伙伴', C.pink], ['集成服务商', '87 分 · 响应迅速', C.blue],
];
const STEPS = ['发起委托', '沙箱搭建', '预览试填', '一键发布', '14 天可回滚'];
function scene8(u) {
  background(u, C.violet, C.cyan, 1);
  const phase2 = E.inOutCubic(prog(u, 5.0, 5.8));
  // 星座
  ctx.save();
  const sc = lerp(1, 1.9, phase2);
  ctx.globalAlpha = 1 - phase2 * .97;
  ctx.translate(CX, CY - 40); ctx.scale(sc, sc); ctx.translate(-CX, -CY + 40);
  const cy0 = CY - 40;
  // 背景小节点
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  const bgN = [];
  for (let i = 0; i < 120; i++) {
    const r = 200 + rnd(i) * 700, a = rnd(i + 1) * 7 + u * .08 * (rnd(i + 2) - .5);
    const x = CX + Math.cos(a) * r * 1.3, y = cy0 + Math.sin(a) * r * .55;
    bgN.push([x, y]);
    ctx.globalAlpha = .5 * E.outCubic(prog(u, rnd(i + 5) * .8, rnd(i + 5) * .8 + .5));
    ctx.fillStyle = i % 4 ? C.cyan : C.violet; ctx.beginPath(); ctx.arc(x, y, 1.5 + rnd(i + 3) * 2.5, 0, 7); ctx.fill();
  }
  ctx.strokeStyle = hexA(C.cyan, .12); ctx.lineWidth = 1;
  for (let i = 0; i < bgN.length; i++) for (let j = i + 1; j < bgN.length; j++) {
    const dx = bgN[i][0] - bgN[j][0], dy = bgN[i][1] - bgN[j][1];
    if (dx * dx + dy * dy < 15000) { ctx.beginPath(); ctx.moveTo(...bgN[i]); ctx.lineTo(...bgN[j]); ctx.stroke(); }
  }
  ctx.restore();
  // 伙伴节点
  const pos = PARTNERS.map((p, i) => {
    const a = i / PARTNERS.length * Math.PI * 2 + u * .12;
    return [CX + Math.cos(a) * 560, cy0 + Math.sin(a) * 250, Math.sin(a)];
  });
  pos.forEach((q, i) => {
    const lp = E.outCubic(prog(u, .5 + i * .15, 1.1 + i * .15));
    if (lp <= 0) return;
    ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.strokeStyle = hexA(PARTNERS[i][2], .5); ctx.lineWidth = 2;
    ctx.beginPath(); ctx.moveTo(CX, cy0); ctx.lineTo(lerp(CX, q[0], lp), lerp(cy0, q[1], lp)); ctx.stroke();
    const f = (u * .7 + i * .37) % 1;
    if (lp >= 1) glowDot(lerp(CX, q[0], f), lerp(cy0, q[1], f), 28, PARTNERS[i][2], .9);
    ctx.restore();
  });
  // 按深度排序绘制
  pos.map((q, i) => [q, i]).sort((a, b) => a[0][2] - b[0][2]).forEach(([q, i]) => {
    const np = E.outBack(prog(u, .8 + i * .15, 1.3 + i * .15));
    if (np <= 0) return;
    const p = PARTNERS[i], s = np * (0.82 + .18 * (q[2] + 1) / 2);
    ctx.save(); ctx.translate(q[0], q[1]); ctx.scale(s, s);
    ctx.shadowColor = hexA(p[2], .7); ctx.shadowBlur = 30;
    glass(-130, -48, 260, 96, 20, 1, p[2]); ctx.shadowBlur = 0;
    ctx.beginPath(); ctx.arc(-92, 0, 24, 0, 7); ctx.fillStyle = hexA(p[2], .3); ctx.fill(); ctx.strokeStyle = p[2]; ctx.lineWidth = 2; ctx.stroke();
    label(p[0].slice(0, 1), -92, 0, 20, '#fff', 'center', 800);
    label(p[0], -56, -14, 20, '#fff', 'left', 700);
    label(p[1], -56, 16, 15, hexA(p[2], 1), 'left', 600);
    ctx.restore();
  });
  // 中心
  const ca = E.outBack(prog(u, 0, .6));
  ctx.save(); ctx.translate(CX, cy0); ctx.scale(ca, ca);
  glowDot(0, 0, 220, C.cyan, .5 + .2 * Math.sin(u * 4));
  ctx.beginPath(); ctx.arc(0, 0, 78, 0, 7);
  const g = ctx.createLinearGradient(-78, -78, 78, 78); g.addColorStop(0, C.cyan); g.addColorStop(1, C.violet);
  ctx.fillStyle = g; ctx.fill();
  label('你的企业', 0, 0, 24, '#fff', 'center', 800);
  ctx.restore();
  ctx.restore();
  capt('partner1', [u, 1.4, 5.2, '05 · 合作伙伴生态', '找对的服务商，帮你把系统搭好', '名录 · 评分 · 标签 · 平台内对话，好伙伴一眼可见', { y: 900, size: 58 }], headline);
  // 第二阶段：委托时间线
  if (u > 5) {
    const ta = E.outCubic(prog(u, 5.2, 5.8));
    ctx.save(); ctx.globalAlpha = ta;
    const y = 470, x0 = 260, x1 = 1660;
    ctx.strokeStyle = 'rgba(255,255,255,.12)'; ctx.lineWidth = 4; ctx.beginPath(); ctx.moveTo(x0, y); ctx.lineTo(x1, y); ctx.stroke();
    const cp = E.inOutSine(prog(u, 5.6, 9.0));
    const g2 = ctx.createLinearGradient(x0, 0, x1, 0); g2.addColorStop(0, C.cyan); g2.addColorStop(.6, C.violet); g2.addColorStop(1, C.green);
    ctx.strokeStyle = g2; ctx.shadowColor = C.cyan; ctx.shadowBlur = 20;
    ctx.beginPath(); ctx.moveTo(x0, y); ctx.lineTo(lerp(x0, x1, cp), y); ctx.stroke(); ctx.shadowBlur = 0;
    // 彗星
    const hx = lerp(x0, x1, cp);
    ctx.save(); ctx.globalCompositeOperation = 'lighter';
    const tg = ctx.createLinearGradient(hx - 260, 0, hx, 0); tg.addColorStop(0, 'rgba(255,255,255,0)'); tg.addColorStop(1, 'rgba(255,255,255,.9)');
    ctx.fillStyle = tg; ctx.fillRect(hx - 260, y - 3, 260, 6); ctx.restore();
    glowDot(hx, y, 120, '#ffffff', .9);
    STEPS.forEach((s, i) => {
      const sx = lerp(x0, x1, i / (STEPS.length - 1));
      const on = cp >= i / (STEPS.length - 1) - .001;
      const pop = E.outBack(prog(u, 5.6 + i / (STEPS.length - 1) * 3.4, 5.9 + i / (STEPS.length - 1) * 3.4));
      ctx.save(); ctx.translate(sx, y); ctx.scale(1 + .25 * Math.sin(pop * Math.PI), 1 + .25 * Math.sin(pop * Math.PI));
      ctx.beginPath(); ctx.arc(0, 0, 30, 0, 7);
      ctx.fillStyle = on ? (i === 4 ? C.green : C.cyan) : 'rgba(30,40,70,1)'; ctx.fill();
      ctx.lineWidth = 2; ctx.strokeStyle = on ? '#fff' : 'rgba(120,160,255,.4)'; ctx.stroke();
      label(String(i + 1), 0, 0, 22, on ? '#04101a' : '#8ab', 'center', 800);
      ctx.restore();
      label(s, sx, y + 70, 26, on ? '#fff' : 'rgba(180,200,240,.5)', 'center', 700);
      const desc = ['企业把需求交给伙伴', '伙伴在沙箱企业里搭', '企业预览、试填、看差异', '审核通过发布到生产', '出问题一键回到发布前'][i];
      label(desc, sx, y + 110, 17, on ? 'rgba(200,225,255,.8)' : 'rgba(180,200,240,.3)', 'center', 400);
      if (on && pop < 1) glowDot(sx, y, 160, i === 4 ? C.green : C.cyan, (1 - pop));
    });
    // 沙箱盾牌图标
    ctx.restore();
    capt('partner2', [u, 5.6, 10, '06 · 委托搭建', '委托服务商 · 沙箱交付 · 一键发布', '伙伴用自己的账号进入，全程留痕，生产数据零打扰', { y: 250, size: 56 }], headline);
  }
}

// =====================================================================
// 场景 9：应用市场 66–74
// =====================================================================
const APPS = ['进销存', '合同台账', '安全隐患', '设备巡检', '人事考勤', '项目管理', '采购审批', '质量追溯', '访客登记', '资产管理',
  '客户 CRM', '工单系统', '仓库管理', '车辆管理', '会议室预约', '培训考试', '费用报销', '生产报工', 'AI 合同审查', 'AI 发票识别'];
const APP_COL = [C.cyan, C.blue, C.violet, C.gold, C.green, C.pink];
function project(X, Y, Z, f = 900, horizon = 430) { return [CX + X * f / Z, horizon + Y * f / Z, f / Z]; }
function scene9(u) {
  background(u, C.blue, C.cyan, .9);
  const rise = E.inOutCubic(prog(u, 4.2, 5.2));
  // 地面卡片
  const travel = u * 520;
  const tiles = [];
  for (let r = 0; r < 18; r++) for (let c = -4; c <= 4; c++) {
    const idx = ((r * 9 + c + 40) * 7) % APPS.length;
    let Z = 400 + r * 360 - (travel % 360) - Math.floor(travel / 360) * 0;
    const rr2 = r + Math.floor(travel / 360);
    Z = 400 + r * 360 - (travel % 360);
    if (Z < 120) continue;
    tiles.push({ X: c * 400, Z, idx: (rr2 * 9 + c + 40) % APPS.length, r: rr2, c });
  }
  tiles.sort((a, b) => b.Z - a.Z);
  ctx.save(); ctx.globalAlpha = 1 - rise * .88;
  tiles.forEach(t => {
    const Y = 380;
    const p0 = project(t.X - 170, Y, t.Z + 140), p1 = project(t.X + 170, Y, t.Z + 140);
    const p2 = project(t.X + 170, Y, t.Z - 140), p3 = project(t.X - 170, Y, t.Z - 140);
    const fog = clamp(1 - (t.Z - 400) / 5600);
    if (p2[0] < -300 || p3[0] > W + 300) return;
    const col = APP_COL[(t.idx + t.r) % APP_COL.length];
    ctx.beginPath(); ctx.moveTo(p0[0], p0[1]); ctx.lineTo(p1[0], p1[1]); ctx.lineTo(p2[0], p2[1]); ctx.lineTo(p3[0], p3[1]); ctx.closePath();
    ctx.fillStyle = hexA(col, .16 * fog); ctx.fill();
    ctx.strokeStyle = hexA(col, .6 * fog); ctx.lineWidth = Math.max(.5, 2 * p2[2]); ctx.stroke();
    const c0 = project(t.X, Y, t.Z);
    const s = c0[2];
    if (s > .12) {
      ctx.save(); ctx.globalAlpha *= fog; ctx.translate(c0[0], c0[1]); ctx.scale(1, .45);
      ctx.font = font(Math.round(70 * s), 700); ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.fillText(APPS[t.idx], 0, 0); ctx.restore();
    }
  });
  // 地平线光
  const hg = ctx.createLinearGradient(0, 360, 0, 520); hg.addColorStop(0, 'rgba(3,5,11,1)'); hg.addColorStop(.35, hexA(C.cyan, .15)); hg.addColorStop(1, 'rgba(3,5,11,0)');
  ctx.fillStyle = hg; ctx.fillRect(0, 360, W, 160);
  ctx.fillStyle = 'rgba(3,5,11,1)'; ctx.fillRect(0, 0, W, 372);
  ctx.restore();
  const bg3 = ctx.createLinearGradient(0, 760, 0, 1080); bg3.addColorStop(0, 'rgba(3,5,11,0)'); bg3.addColorStop(.45, 'rgba(3,5,11,.82)'); bg3.addColorStop(1, 'rgba(3,5,11,.9)');
  ctx.fillStyle = bg3; ctx.fillRect(0, 760, W, 320);
  // 上方漂浮的立体卡片墙
  ctx.save(); ctx.globalAlpha = (1 - rise) * E.outCubic(prog(u, 0, .6));
  for (let i = 0; i < 7; i++) {
    const x = ((i * 300 - u * 90) % 2100 + 2100) % 2100 - 90, y = 150 + BADGE_DY * .6 + Math.sin(u + i) * 20 + (i % 2) * 70;
    const col = APP_COL[i % APP_COL.length];
    ctx.save(); ctx.translate(x, y);
    glass(-110, -50, 220, 100, 14, .85, col);
    ctx.fillStyle = hexA(col, .8); rr(-90, -28, 40, 40, 10); ctx.fill();
    label(APPS[(i * 3) % APPS.length], -38, -8, 20, '#fff', 'left', 700);
    label('★ 4.' + (6 + i % 4) + '  ·  ' + (1 + i) * 230 + ' 家在用', -90, 30, 13, 'rgba(200,225,255,.7)', 'left');
    ctx.restore();
  }
  ctx.restore();
  capt('market1', [u, .6, 4.4, '07 · 应用市场', '拿来即用：系统、模板、AI 小工具', '服务商上架 · 买前看得见结构 · 装前自动预检', { y: 905, size: 58 }], headline);
  // 组合包
  if (u > 4.0) {
    const SEL = [['进销存', C.cyan], ['合同台账', C.blue], ['AI 小工具 ×3', C.violet]];
    const merge = E.inOutCubic(prog(u, 5.4, 6.2));
    SEL.forEach((s, i) => {
      const ap = E.outBack(prog(u, 4.3 + i * .15, 4.9 + i * .15));
      const sx = 460 + i * 500, sy = lerp(900, 420, ap);
      const x = lerp(sx, CX - 330 + i * 330, merge), y = lerp(sy, 360, merge);
      ctx.save(); ctx.translate(x, y); ctx.scale(lerp(1.1, .8, merge), lerp(1.1, .8, merge));
      ctx.shadowColor = hexA(s[1], .7); ctx.shadowBlur = 40; glass(-170, -70, 340, 140, 18, clamp(ap), s[1]); ctx.shadowBlur = 0;
      ctx.globalAlpha = clamp(ap);
      ctx.fillStyle = hexA(s[1], .85); rr(-140, -30, 60, 60, 14); ctx.fill();
      label(s[0], -60, 0, 28, '#fff', 'left', 800);
      ctx.restore();
    });
    const ba = E.outBack(prog(u, 5.9, 6.5));
    if (ba > 0) {
      ctx.save(); ctx.translate(CX, 360); ctx.scale(ba, ba);
      ctx.globalCompositeOperation = 'source-over';
      rr(-560, -120, 1120, 240, 28); ctx.lineWidth = 3; ctx.strokeStyle = C.gold; ctx.shadowColor = C.gold; ctx.shadowBlur = 40; ctx.stroke(); ctx.shadowBlur = 0;
      rr(-110, -142, 220, 44, 22); ctx.fillStyle = C.gold; ctx.fill();
      label('组合包 · 一次装齐', 0, -120, 19, '#2a1a00', 'center', 800);
      ctx.restore();
      // 三步安装
      const steps = ['① 装到哪', '② 人员映射', '③ 一键安装'];
      steps.forEach((s, i) => {
        const sp = E.outCubic(prog(u, 6.3 + i * .3, 6.6 + i * .3));
        const x = CX - 420 + i * 420;
        ctx.save(); ctx.globalAlpha = sp;
        rr(x - 170, 560, 340, 64, 32); ctx.fillStyle = i === 2 && u > 7.2 ? hexA(C.green, .3) : 'rgba(255,255,255,.06)'; ctx.fill();
        ctx.strokeStyle = i === 2 && u > 7.2 ? C.green : hexA(C.cyan, .5); ctx.lineWidth = 1.5; ctx.stroke();
        label(s, x, 592, 24, '#fff', 'center', 700);
        ctx.restore();
        if (i < 2) { ctx.save(); ctx.globalAlpha = sp; label('→', x + 210, 592, 28, C.cyan, 'center', 700); ctx.restore(); }
      });
      // 进度条
      const ip = E.inOutSine(prog(u, 6.9, 7.8));
      rr(CX - 400, 680, 800, 10, 5); ctx.fillStyle = 'rgba(255,255,255,.08)'; ctx.fill();
      if (ip > 0) { rr(CX - 400, 680, 800 * ip, 10, 5); const g = ctx.createLinearGradient(CX - 400, 0, CX + 400, 0); g.addColorStop(0, C.cyan); g.addColorStop(1, C.green); ctx.fillStyle = g; ctx.fill(); }
      label(ip >= 1 ? '安装完成 ✓' : '正在安装 ' + Math.round(ip * 100) + '%', CX, 720, 18, ip >= 1 ? C.green : 'rgba(200,225,255,.8)', 'center', 600, clamp(ip * 5));
    }
    capt('market2', [u, 6.0, 8, null, '组合售卖，一单搞定一整套', null, { y: 860, size: 56 }], headline);
  }
}

// =====================================================================
// 场景 10：节奏快剪 74–80
// =====================================================================
const BEATS = [['搭建', C.cyan], ['生成', C.violet], ['问数', C.blue], ['审批', C.gold], ['委托', C.green], ['上架', C.pink], ['安装', C.gold], ['增长', C.cyan]];
function scene10(u) {
  const bi = Math.floor(u / .5);
  if (bi < BEATS.length) {
    const bu = u - bi * .5;
    const [w, col] = BEATS[bi];
    ctx.fillStyle = C.bg; ctx.fillRect(0, 0, W, H);
    // 底色闪
    ctx.fillStyle = hexA(col, .55 * Math.exp(-bu * 9)); ctx.fillRect(0, 0, W, H);
    // 放射线
    ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.translate(CX, CY);
    for (let k = 0; k < 40; k++) {
      const a = k / 40 * Math.PI * 2 + bi;
      const r0 = 200 + bu * 900, r1 = r0 + 200 + rnd(k + bi) * 400;
      ctx.strokeStyle = hexA(col, .25 * (1 - bu * 2)); ctx.lineWidth = 2;
      ctx.beginPath(); ctx.moveTo(Math.cos(a) * r0, Math.sin(a) * r0); ctx.lineTo(Math.cos(a) * r1, Math.sin(a) * r1); ctx.stroke();
    }
    ctx.restore();
    // 环
    ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.strokeStyle = hexA(col, 1 - bu * 2); ctx.lineWidth = 3;
    ctx.beginPath(); ctx.arc(CX, CY, 180 + E.outExpo(bu * 2) * 500, 0, 7); ctx.stroke(); ctx.restore();
    const s = lerp(1.35, 1, E.outExpo(clamp(bu * 4)));
    ctx.save(); ctx.translate(CX, CY); ctx.scale(s, s); ctx.translate(-CX, -CY);
    const amt = 18 * Math.exp(-bu * 8);
    rgbSplit(w, CX, CY, 260, 900, amt, .9);
    ctx.save(); ctx.shadowColor = col; ctx.shadowBlur = 50;
    label(w, CX, CY, 260, '#ffffff', 'center', 900, .92); ctx.restore();
    ctx.restore();
    label(String(bi + 1).padStart(2, '0') + ' / 08', 120, 120, 20, hexA(col, .9), 'left', 600);
  } else {
    const fu = u - 4;
    background(fu, C.cyan, C.violet, 1.3);
    starfield(fu, fu * 200, 600, .4);
    const s = lerp(1.25, 1, E.outExpo(clamp(fu * 1.5)));
    ctx.save(); ctx.translate(CX, CY); ctx.scale(s, s); ctx.translate(-CX, -CY);
    txt('一个平台，全部搞定', CX, CY, { size: 110, weight: 900, u: fu, stagger: .03, dur: .4, glow: 40, spacing: 10, grad: ['#ffffff', '#9ff3ff', '#c8b8ff', '#ffffff'] });
    ctx.restore();
  }
}

// =====================================================================
// 场景 11：落版 80–90
// =====================================================================
function scene11(u) {
  background(u, C.blue, C.violet, 1);
  // 粒子汇聚
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  const conv = E.inOutCubic(prog(u, 0, 2.2));
  for (let i = 0; i < 700; i++) {
    const sx = rnd(i) * W * 1.4 - W * .2, sy = rnd(i + 1) * H * 1.4 - H * .2;
    const ang = rnd(i + 2) * Math.PI * 2 + u * .2;
    const r = 120 + rnd(i + 3) * 30 + (i % 3) * 140 * rnd(i + 4);
    const tx = CX + Math.cos(ang) * r * 1.2, ty = CY - 170 + Math.sin(ang) * r * .5;
    const x = lerp(sx, tx, conv), y = lerp(sy, ty, conv);
    ctx.globalAlpha = .5 * rnd(i + 5) * (1 - .5 * conv);
    ctx.fillStyle = i % 3 ? C.cyan : C.violet;
    ctx.beginPath(); ctx.arc(x, y, .8 + rnd(i + 6) * 1.6, 0, 7); ctx.fill();
  }
  ctx.restore();
  const push = 1 + u * .01;
  ctx.save(); ctx.translate(CX, CY); ctx.scale(push, push); ctx.translate(-CX, -CY);
  logo(CX, CY - 170, 80, prog(u, .8, 2.4), 1 + .25 * Math.sin(u * 2.5));
  txt('津点云', CX, CY + 10, { size: 120, weight: 800, u: u - 1.6, stagger: .12, dur: .8, spacing: 34, glow: 36, blur: 24, grad: ['#e8fbff', '#7fe9ff', '#9d8bff', '#ffffff'] });
  txt('让每个想法，都长成系统', CX, CY + 140, { size: 52, weight: 500, u: u - 2.8, stagger: .07, dur: .7, spacing: 8, glow: 18, color: '#ffffff' });
  // 细线
  const lw = E.outExpo(prog(u, 3.6, 4.6)) * 360;
  ctx.save(); ctx.globalCompositeOperation = 'lighter';
  const g = ctx.createLinearGradient(CX - lw, 0, CX + lw, 0); g.addColorStop(0, 'rgba(61,242,255,0)'); g.addColorStop(.5, 'rgba(61,242,255,.9)'); g.addColorStop(1, 'rgba(61,242,255,0)');
  ctx.fillStyle = g; ctx.fillRect(CX - lw, CY + 205, lw * 2, 1.5); ctx.restore();
  txt('津点云平台 · AI 版', CX, CY + 250, { size: 26, weight: 600, u: u - 4.0, stagger: .03, spacing: 10, color: '#cfeaff' });
  txt('零代码  ×  AI 生成  ×  伙伴生态  ×  应用市场', CX, CY + 300, { size: 20, weight: 400, u: u - 4.5, stagger: .015, spacing: 4, color: hexA(C.cyan, .8) });
  ctx.restore();
  const fo = E.inOutSine(prog(u, 8.3, 10));
  if (fo > 0) { ctx.fillStyle = `rgba(0,0,0,${fo})`; ctx.fillRect(0, 0, W, H); }
}


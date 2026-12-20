// 系列短片（10 支）：通用镜头 + 各片时间线 + 预留位（Logo / 二维码 / 结尾空白）。
// 依赖 engine.js（工具函数与 v2 场景）。series.html?v=01 … ?v=10 选择影片。
'use strict';

const VERT = H > W;
const D2 = window.SHOTS2 || {};
// ---------------- 预留位（全系列固定） ----------------
const SLOT = VERT
  ? { logo: { x: 390, y: 96, w: 300, h: 110 }, qr: { x: 390, y: 1130, w: 300, h: 300 } }
  : { logo: { x: 56, y: 40, w: 320, h: 112 }, qr: { x: 1540, y: 540, w: 300, h: 300 } };
window.SLOT = SLOT;

// 镜头复用：截取已有场景的一段并变速
const seg = (fn, off = 0, speed = 1) => u => fn(off + u * speed);
// AI 生成镜头整体下移 70px，输入框不压在顶部 Logo 带里
const aiGen = u => { ctx.translate(0, 70); scene5(u); };

// ---------------- 通用小部件 ----------------
function blankBg() {
  const g = ctx.createLinearGradient(0, 0, 0, H);
  g.addColorStop(0, '#0b1428'); g.addColorStop(1, '#050913');
  ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
}
function shotCard(img, sx, sy, sw, sh, dx, dy, dw, dh, r = 16, edge = C.cyan, a = 1) {
  if (!img || !img.width) return;
  ctx.save(); ctx.globalAlpha *= a;
  ctx.shadowColor = hexA(edge, .45); ctx.shadowBlur = 50;
  rr(dx, dy, dw, dh, r); ctx.fillStyle = '#fff'; ctx.fill(); ctx.shadowBlur = 0;
  ctx.save(); rr(dx, dy, dw, dh, r); ctx.clip();
  ctx.drawImage(img, sx, sy, sw, sh, dx, dy, dw, dh); ctx.restore();
  rr(dx, dy, dw, dh, r); ctx.lineWidth = 1.5; ctx.strokeStyle = hexA(edge, .6); ctx.stroke();
  ctx.restore();
}
function pill(text, x, y, color = C.blue, size = 20, a = 1, fg = '#fff') {
  ctx.save(); ctx.globalAlpha *= a; ctx.font = font(size, 700);
  const w = ctx.measureText(text).width + size * 1.6, h = size * 1.9;
  rr(x - w / 2, y - h / 2, w, h, h / 2); ctx.fillStyle = color; ctx.fill();
  label(text, x, y, size, fg, 'center', 700); ctx.restore();
  return w;
}
function checkIcon(x, y, r, color = C.green, a = 1) {
  ctx.save(); ctx.globalAlpha *= a;
  ctx.beginPath(); ctx.arc(x, y, r, 0, 7); ctx.fillStyle = color; ctx.fill();
  ctx.strokeStyle = '#04140c'; ctx.lineWidth = r * .22; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
  ctx.beginPath(); ctx.moveTo(x - r * .45, y); ctx.lineTo(x - r * .1, y + r * .38); ctx.lineTo(x + r * .48, y - r * .35); ctx.stroke();
  ctx.restore();
}
// 镜头关键帧插值：[[t, a, b, c], ...]
function keyf(list, u) {
  if (u <= list[0][0]) return list[0].slice(1);
  for (let i = 1; i < list.length; i++) {
    if (u < list[i][0]) {
      const p = E.inOutCubic(prog(u, list[i - 1][0], list[i][0]));
      return list[i].slice(1).map((v, k) => lerp(list[i - 1][k + 1], v, p));
    }
  }
  return list[list.length - 1].slice(1);
}
// 侧边要点（打勾逐条出现）
function bullets(u, items, x, y, gap = 92, align = 'left', size = 34) {
  items.forEach(([t, s, sub], i) => {
    const a = env(u, t, 99, .4, .1);
    if (a <= 0) return;
    const yy = y + i * gap, dx = (1 - E.outCubic(prog(u, t, t + .5))) * 40;
    ctx.save(); ctx.globalAlpha *= a;
    if (align === 'left') {
      checkIcon(x + dx + 20, yy, 20, C.green);
      label(s, x + dx + 58, yy - (sub ? 12 : 0), size, '#fff', 'left', 700);
      if (sub) label(sub, x + dx + 58, yy + 26, 20, 'rgba(200,225,255,.75)', 'left', 400);
    } else {
      checkIcon(x - dx - 20, yy, 20, C.green);
      label(s, x - dx - 58, yy - (sub ? 12 : 0), size, '#fff', 'right', 700);
      if (sub) label(sub, x - dx - 58, yy + 26, 20, 'rgba(200,225,255,.75)', 'right', 400);
    }
    ctx.restore();
  });
}
// 打字覆盖：盖住输入框的占位文字，逐字打出（页面坐标 → 屏幕坐标）
function typeOver(cam, u, t0, t1, rect, text, size = 14, opt = {}) {
  if (u < t0 - .05) return;
  const [x, y] = cam.map(rect[0], rect[1]);
  const w = rect[2] * cam.k, h = rect[3] * cam.k;
  const n = Math.floor(clamp((u - t0) / (t1 - t0)) * [...text].length);
  ctx.save();
  const pad = (opt.pad ?? 3) * cam.k;
  ctx.fillStyle = opt.bg || '#fff'; ctx.fillRect(x + pad, y + pad, w - pad * 2 - (opt.right || 0) * cam.k, h - pad * 2);
  ctx.font = font(size * cam.k, 400); ctx.fillStyle = opt.color || '#303133'; ctx.textBaseline = 'middle';
  const s = [...text].slice(0, n).join('');
  const tx = x + (opt.indent ?? 12) * cam.k, ty = opt.top ? y + (opt.top) * cam.k : y + h / 2;
  ctx.fillText(s, tx, ty);
  if (u < t1 + .6 && Math.floor(u * 2.5) % 2 === 0) {
    ctx.fillStyle = '#2f6bff'; ctx.fillRect(tx + ctx.measureText(s).width + 2, ty - size * cam.k * .6, 1.6 * cam.k, size * cam.k * 1.2);
  }
  ctx.restore();
}

// ---------------- 镜头：开场大字 ----------------
function hookScene(lines, opt = {}) {
  return u => {
    background(u, opt.tint || C.blue, opt.tint2 || C.violet, 1);
    starfield(u, u * (opt.speed || 160), VERT ? 700 : 800, opt.warp ? E.inCubic(prog(u, opt.warp[0], opt.warp[1])) * 3 : 0);
    const n = lines.length;
    const size = opt.size || (VERT ? 120 : 110);
    const gap = size * 1.35;
    lines.forEach((ln0, i) => {
      const ln = typeof ln0 === 'string' ? { t: ln0 } : ln0;  // 注意：字符串自带 .small() 方法，必须先转对象
      const t = (opt.at || [])[i] ?? i * .55 + .15;
      const y = CY + (i - (n - 1) / 2) * gap + (opt.dy || 0);
      const s = ln.small ? size * .45 : size;
      txt(ln.t, CX, y, { size: s, weight: ln.small ? 500 : 900, u: u - t, stagger: ln.small ? .02 : .06, dur: .5,
        glow: ln.small ? 0 : 30, spacing: ln.small ? 6 : 6, color: ln.color || '#fff',
        grad: ln.small || ln.color ? null : ['#ffffff', '#9ff3ff', '#c8b8ff', '#ffffff'], outAt: opt.out ? opt.out - t : null });
    });
  };
}
// 节拍大字（每拍一个词）
function beatWords(words, per = .5, tail) {
  return u => {
    const bi = Math.floor(u / per);
    if (bi < words.length) {
      const bu = (u - bi * per) / per * .5;
      const [w, col] = words[bi];
      ctx.fillStyle = C.bg; ctx.fillRect(0, 0, W, H);
      ctx.fillStyle = hexA(col, .5 * Math.exp(-bu * 9)); ctx.fillRect(0, 0, W, H);
      ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.strokeStyle = hexA(col, Math.max(0, 1 - bu * 2)); ctx.lineWidth = 3;
      ctx.beginPath(); ctx.arc(CX, CY, 180 + E.outExpo(bu * 2) * 500, 0, 7); ctx.stroke(); ctx.restore();
      const s = lerp(1.35, 1, E.outExpo(clamp(bu * 4)));
      const fs = VERT ? 170 : Math.min(230, 1500 / [...w].length);
      ctx.save(); ctx.translate(CX, CY); ctx.scale(s, s); ctx.translate(-CX, -CY);
      rgbSplit(w, CX, CY, fs, 900, 18 * Math.exp(-bu * 8), .9);
      ctx.save(); ctx.shadowColor = col; ctx.shadowBlur = 50; label(w, CX, CY, fs, '#fff', 'center', 900, .92); ctx.restore();
      ctx.restore();
    } else if (tail) {
      const fu = u - words.length * per;
      background(fu, C.cyan, C.violet, 1.2);
      starfield(fu, fu * 200, 600, .3);
      txt(tail, CX, CY, { size: VERT ? 84 : 96, weight: 900, u: fu, stagger: .03, dur: .4, glow: 36, spacing: 8, grad: ['#ffffff', '#9ff3ff', '#c8b8ff', '#ffffff'] });
    }
  };
}

// ---------------- 镜头：真实页面（截图 + 相机 + 光标 + 点击 + 拖拽 + 打字） ----------------
function realScene(cfg) {
  return u => {
    darkStage(u, cfg.tint || C.blue);
    const rise = E.outCubic(prog(u, 0, .8));
    const [cx, cy, zoom] = keyf(cfg.cam, u);
    const cam = makeCam(cx, cy + (1 - rise) * 220, zoom * lerp(.86, 1, rise));
    // 底图切换（.18 秒交叉淡化）
    let base = IMG[cfg.shots[0][1]], next = null, mix = 0;
    for (let i = 1; i < cfg.shots.length; i++) {
      const [t, name] = cfg.shots[i];
      if (u >= t + .18) base = IMG[name];
      else if (u >= t) { next = IMG[name]; mix = prog(u, t, t + .18); }
    }
    browserWindow(cam, base, next, mix, cfg.title || '工作台', rise);
    (cfg.type || []).forEach(ty => { if (!ty.until || u < ty.until) typeOver(cam, u, ty.t0, ty.t1, ty.rect, ty.text, ty.size, ty); });
    if (cfg.overlay) { ctx.save(); cfg.overlay(u, cam); ctx.restore(); }
    // 拖拽
    let dragCur = null;
    (cfg.drags || []).forEach(d => {
      if (u < d.t0 || u > d.t1 + .6) return;
      const p = prog(u, d.t0, d.t1);
      const pt = smoothPath(d.from, d.to, p, 80);
      if (u <= d.t1) {
        dragCur = pt;
        if (d.slot) { const [sx, sy] = cam.map(d.slot[0], d.slot[1]); dropSlot(sx, sy, d.slot[2] * cam.k, d.slot[3] * cam.k, cam.k, prog(u, d.t0 + (d.t1 - d.t0) * .4, d.t1)); }
        const [gx, gy] = cam.map(...pt);
        dragGhost(gx, gy, d.ghost[0] * cam.k, d.ghost[1] * cam.k, d.text, cam.k, Math.sin(p * Math.PI) * .06);
      } else if (d.slot) {
        const lp = prog(u, d.t1, d.t1 + .6);
        const [dx, dy] = cam.map(d.slot[0], d.slot[1]);
        ctx.save(); ctx.globalAlpha = 1 - lp; ctx.strokeStyle = '#2f6bff'; ctx.lineWidth = 3;
        rr(dx - lp * 12, dy - lp * 12, d.slot[2] * cam.k + lp * 24, d.slot[3] * cam.k + lp * 24, 10); ctx.stroke(); ctx.restore();
        glowDot(dx + d.slot[2] * cam.k / 2, dy + d.slot[3] * cam.k / 2, 200 * cam.k, C.cyan, .35 * (1 - lp));
      }
    });
    // 点击波纹
    let press = 0;
    (cfg.clicks || []).forEach(([t, x, y, col]) => {
      const [sx, sy] = cam.map(x, y);
      clickRipple(sx, sy, prog(u, t, t + .45), col || '#2f6bff');
      press = Math.max(press, Math.sin(prog(u, t - .08, t + .14) * Math.PI));
    });
    if (cfg.cursor && u >= cfg.cursor[0][0] - .01 && u <= cfg.cursor[cfg.cursor.length - 1][0] + (cfg.cursorHold ?? .4)) {
      const pt = dragCur || keyf(cfg.cursor, u);
      const [x, y] = cam.map(...pt);
      cursor(x, y, 1, dragCur ? .5 : press * .6);
    }
    if (cfg.badge) {
      const [t0, t1, num, text, col] = cfg.badge;
      const a = env(u, t0, t1, .25, .25);
      if (a > 0) {
        ctx.save(); ctx.globalAlpha = a; ctx.translate(0, BADGE_DY);
        ctx.font = font(20, 600); const w = ctx.measureText(text).width + 90;
        rr(120, 130, w, 60, 30); ctx.fillStyle = 'rgba(8,14,30,.82)'; ctx.fill(); ctx.strokeStyle = hexA(col || C.cyan, .7); ctx.lineWidth = 1.5; ctx.stroke();
        label(num, 152, 160, 22, col || C.cyan, 'center', 800);
        label(text, 180, 160, 20, '#fff', 'left', 600);
        ctx.restore();
      }
    }
    (cfg.captions || []).forEach(c => captionPill(u, ...c));
  };
}

// ---------------- 镜头：手机 ----------------
// 屏幕坐标 390×844（顶部 40 为状态栏），截图画在 y=40 处
function phoneFrame(x, y, s, drawScreen, tilt = 0) {
  const sw = 390 * s, sh = 844 * s, b = 14 * s;
  ctx.save(); ctx.translate(x, y); ctx.rotate(tilt); ctx.translate(-x, -y);
  ctx.save(); ctx.shadowColor = hexA(C.blue, .6); ctx.shadowBlur = 90;
  rr(x - sw / 2 - b, y - sh / 2 - b, sw + 2 * b, sh + 2 * b, 58 * s); ctx.fillStyle = '#0a0e18'; ctx.fill(); ctx.restore();
  const g = ctx.createLinearGradient(x - sw / 2, y - sh / 2, x + sw / 2, y + sh / 2);
  g.addColorStop(0, '#8fa6d6'); g.addColorStop(.5, '#2a3554'); g.addColorStop(1, '#9fb5e6');
  rr(x - sw / 2 - b, y - sh / 2 - b, sw + 2 * b, sh + 2 * b, 58 * s); ctx.lineWidth = 3 * s; ctx.strokeStyle = g; ctx.stroke();
  ctx.save(); rr(x - sw / 2, y - sh / 2, sw, sh, 46 * s); ctx.clip();
  ctx.translate(x - sw / 2, y - sh / 2); ctx.scale(s, s);
  ctx.fillStyle = '#f5f7fa'; ctx.fillRect(0, 0, 390, 844);
  drawScreen();
  // 状态栏
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, 390, 40);
  label('9:41', 34, 22, 15, '#111', 'left', 700);
  ctx.fillStyle = '#111'; rr(330, 15, 24, 12, 3); ctx.fill(); ctx.fillRect(355, 19, 2, 4);
  for (let k = 0; k < 4; k++) ctx.fillRect(300 + k * 5, 25 - k * 3, 3, 3 + k * 3);
  ctx.restore();
  rr(x - 58 * s, y - sh / 2 + 10 * s, 116 * s, 32 * s, 16 * s); ctx.fillStyle = '#000'; ctx.fill();
  // 玻璃反光
  ctx.save(); rr(x - sw / 2, y - sh / 2, sw, sh, 46 * s); ctx.clip(); ctx.globalCompositeOperation = 'lighter';
  const rg = ctx.createLinearGradient(x - sw / 2, y - sh / 2, x + sw / 4, y + sh / 2);
  rg.addColorStop(0, 'rgba(255,255,255,.07)'); rg.addColorStop(.45, 'rgba(255,255,255,0)'); ctx.fillStyle = rg; ctx.fillRect(x - sw / 2, y - sh / 2, sw, sh);
  ctx.restore();
  ctx.restore();
}
function screenImg(name, dy = 0, a = 1) {
  const im = IMG[name]; if (!im || !im.width) return;
  ctx.save(); ctx.globalAlpha *= a; ctx.drawImage(im, 0, 40 - dy, 390, 390 * im.height / im.width); ctx.restore();
}
function tapAt(x, y, p) {
  if (p <= 0 || p >= 1) return;
  ctx.save(); ctx.globalAlpha = (1 - p) * .9; ctx.fillStyle = 'rgba(47,107,255,.25)';
  ctx.beginPath(); ctx.arc(x, y, 10 + p * 30, 0, 7); ctx.fill();
  ctx.strokeStyle = '#2f6bff'; ctx.lineWidth = 2; ctx.stroke(); ctx.restore();
  ctx.save(); ctx.globalAlpha = Math.sin(clamp(p * 2) * Math.PI) * .8; ctx.fillStyle = 'rgba(20,30,60,.35)';
  ctx.beginPath(); ctx.arc(x, y, 16, 0, 7); ctx.fill(); ctx.restore();
}
function pushCard(p, title, body, y = 52) {
  if (p <= 0) return;
  const yy = lerp(-110, y, E.outBack(clamp(p)));
  ctx.save(); ctx.shadowColor = 'rgba(0,0,0,.25)'; ctx.shadowBlur = 24;
  rr(12, yy, 366, 84, 20); ctx.fillStyle = 'rgba(255,255,255,.97)'; ctx.fill(); ctx.shadowBlur = 0;
  rr(26, yy + 18, 44, 44, 12); const g = ctx.createLinearGradient(26, yy + 18, 70, yy + 62); g.addColorStop(0, '#3a7bff'); g.addColorStop(1, '#6a4dff'); ctx.fillStyle = g; ctx.fill();
  label('✓', 48, yy + 40, 22, '#fff', 'center', 800);
  label(title, 84, yy + 30, 16, '#111', 'left', 700);
  label('刚刚', 362, yy + 30, 13, '#999', 'right', 400);
  label(body, 84, yy + 56, 14, '#555', 'left', 400);
  ctx.restore();
}
function toast(p, text, y = 420) {
  const a = Math.min(E.outCubic(prog(p, 0, .15)), 1 - prog(p, .8, 1));
  if (a <= 0) return;
  ctx.save(); ctx.globalAlpha = a; ctx.font = font(16, 600);
  const w = ctx.measureText(text).width + 70;
  rr(195 - w / 2, y - 26, w, 52, 14); ctx.fillStyle = 'rgba(20,24,36,.86)'; ctx.fill();
  checkIcon(195 - w / 2 + 28, y, 11, C.green);
  label(text, 195 - w / 2 + 48, y, 16, '#fff', 'left', 600); ctx.restore();
}
function photoThumb(x, y, w, h, p = 1) {
  ctx.save(); ctx.globalAlpha *= p;
  rr(x, y, w, h, 6); ctx.save(); ctx.clip();
  const g = ctx.createLinearGradient(x, y, x, y + h); g.addColorStop(0, '#5b6576'); g.addColorStop(1, '#2c3240'); ctx.fillStyle = g; ctx.fillRect(x, y, w, h);
  ctx.fillStyle = '#9aa3ad'; ctx.fillRect(x + w * .22, y + h * .18, w * .56, h * .66);
  ctx.fillStyle = '#6c757f'; ctx.fillRect(x + w * .27, y + h * .25, w * .46, h * .52);
  ctx.fillStyle = '#ffcc00'; ctx.beginPath(); ctx.moveTo(x + w * .5, y + h * .32); ctx.lineTo(x + w * .62, y + h * .56); ctx.lineTo(x + w * .38, y + h * .56); ctx.closePath(); ctx.fill();
  label('!', x + w * .5, y + h * .48, h * .16, '#222', 'center', 900);
  ctx.restore(); ctx.restore();
}
// 合成的手机审批详情页（仿 Element 风格）
function approveScreen(u, tApprove) {
  const done = u > tApprove + .15;
  ctx.fillStyle = '#f5f7fa'; ctx.fillRect(0, 40, 390, 804);
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 40, 390, 52);
  label('‹', 22, 66, 30, '#303133', 'center', 400); label('审批详情', 195, 66, 18, '#303133', 'center', 700);
  ctx.fillStyle = '#ebeef5'; ctx.fillRect(0, 92, 390, 1);
  rr(12, 104, 366, 300, 12); ctx.fillStyle = '#fff'; ctx.fill();
  label('隐患整改审批', 30, 134, 19, '#303133', 'left', 700);
  pill(done ? '已通过' : '审批中', 330, 134, done ? '#e1f3d8' : '#fdf6ec', 13, 1, done ? '#529b2e' : '#b88230');
  [['隐患编号', 'YH-20261208-003'], ['隐患标题', '二号车间配电箱柜门未关闭'], ['隐患等级', '一般'], ['所在部门', '二号车间'], ['整改责任人', '王工']].forEach(([k, v], i) => {
    label(k, 30, 176 + i * 36, 15, '#909399', 'left', 400); label(v, 130, 176 + i * 36, 15, '#303133', 'left', 500);
  });
  label('现场照片', 30, 356, 15, '#909399', 'left', 400); photoThumb(130, 338, 64, 48);
  rr(12, 416, 366, 250, 12); ctx.fillStyle = '#fff'; ctx.fill();
  label('审批进度', 30, 446, 17, '#303133', 'left', 700);
  const steps = [['提交', '张三 · 巡检员', true], ['部门负责人', done ? '你 · 已同意' : '你 · 待审批', done], ['安全员 · 复核', '待处理', false]];
  steps.forEach(([t, s, ok], i) => {
    const yy = 486 + i * 58;
    if (i < 2) { ctx.fillStyle = '#e4e7ed'; ctx.fillRect(41, yy + 10, 2, 48); }
    ctx.beginPath(); ctx.arc(42, yy, 9, 0, 7); ctx.fillStyle = ok ? '#67c23a' : (i === 1 ? '#409eff' : '#c0c4cc'); ctx.fill();
    label(t, 64, yy - 2, 15, '#303133', 'left', 600); label(s, 64, yy + 20, 13, ok ? '#67c23a' : '#909399', 'left', 400);
  });
  // 底部按钮
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 770, 390, 74);
  rr(20, 786, 160, 44, 8); ctx.strokeStyle = '#dcdfe6'; ctx.lineWidth = 1; ctx.stroke(); label('退回', 100, 808, 16, '#606266', 'center', 600);
  rr(200, 786, 170, 44, 8); ctx.fillStyle = done ? '#95d475' : '#409eff'; ctx.fill(); label(done ? '已同意' : '同意', 285, 808, 16, '#fff', 'center', 700);
  if (done) {
    const sp = E.outBack(prog(u, tApprove + .15, tApprove + .5));
    ctx.save(); ctx.translate(300, 250); ctx.rotate(-.25); ctx.scale(lerp(2.2, 1, sp), lerp(2.2, 1, sp)); ctx.globalAlpha = clamp(sp) * .85;
    ctx.strokeStyle = '#67c23a'; ctx.lineWidth = 4; ctx.beginPath(); ctx.arc(0, 0, 46, 0, 7); ctx.stroke();
    ctx.lineWidth = 1.5; ctx.beginPath(); ctx.arc(0, 0, 38, 0, 7); ctx.stroke();
    label('已同意', 0, 0, 20, '#67c23a', 'center', 900); ctx.restore();
  }
}
function submitBar(u, tTap) {
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 770, 390, 74);
  ctx.fillStyle = '#ebeef5'; ctx.fillRect(0, 770, 390, 1);
  const pr = Math.sin(prog(u, tTap - .05, tTap + .2) * Math.PI);
  rr(20 + pr * 3, 786 + pr * 2, 350 - pr * 6, 44, 8); ctx.fillStyle = '#409eff'; ctx.fill();
  label('提交', 195, 808, 17, '#fff', 'center', 700);
}
// 手机镜头：phase 列表决定屏幕内容
function phoneScene(cfg) {
  return u => {
    darkStage(u, cfg.tint || C.blue);
    const ap = E.outCubic(prog(u, 0, .8));
    const px = cfg.x ?? CX, py = (cfg.y ?? CY) + (1 - ap) * 300, s = cfg.s || .98;
    if (cfg.glow !== false) glowDot(px, py, 520, C.blue, .25);
    phoneFrame(px, py, s, () => cfg.screen(u), (cfg.tilt || 0) * (1 - ap * .4));
    if (cfg.side) { ctx.save(); cfg.side(u); ctx.restore(); }
    (cfg.captions || []).forEach(c => captionPill(u, ...c));
  };
}
// 手机：首页 → 推送 → 点进待办
function phHome(u, t) {
  screenImg('m_home', 0);
  pushCard(prog(u, t.push, t.push + .5), '待审批 · 隐患整改', '二号车间配电箱柜门未关闭，请审批', 52);
  if (t.tap) tapAt(195, 583, prog(u, t.tap, t.tap + .5));
}
function phForm(u, t) {
  screenImg('m_form', 0);
  // 现场照片：拍照后出现缩略图
  if (t.shoot) {
    const fl = prog(u, t.shoot, t.shoot + .35);
    tapAt(90, 700, prog(u, t.shoot - .5, t.shoot));
    if (u > t.shoot) { photoThumb(22, 667, 112, 84, E.outCubic(prog(u, t.shoot + .1, t.shoot + .4))); }
    if (fl > 0 && fl < 1) { ctx.fillStyle = `rgba(255,255,255,${(1 - fl) * .9})`; ctx.fillRect(0, 0, 390, 844); }
  }
  submitBar(u, t.submit ?? 99);
  if (t.submit) { tapAt(195, 808, prog(u, t.submit, t.submit + .5)); toast(prog(u, t.submit + .2, t.submit + 1.6), '提交成功，已推送给负责人'); }
}

// 合成的手机看板页
function phDash(u) {
  ctx.fillStyle = '#f5f7fa'; ctx.fillRect(0, 40, 390, 804);
  ctx.fillStyle = '#fff'; ctx.fillRect(0, 40, 390, 52);
  label('‹', 22, 66, 30, '#303133', 'center', 400); label('安全生产看板', 195, 66, 18, '#303133', 'center', 700);
  [['本月隐患', 128, '项', '#2f6bff'], ['整改率', 96.4, '%', '#67c23a']].forEach(([k, v, unit, col], i) => {
    const x = 12 + i * 189;
    rr(x, 104, 177, 104, 12); ctx.fillStyle = '#fff'; ctx.fill();
    label(k, x + 16, 128, 14, '#909399', 'left', 500);
    const vv = v * E.outCubic(prog(u, .3, 1.5));
    label((v % 1 ? vv.toFixed(1) : Math.round(vv)) + unit, x + 16, 172, 30, col, 'left', 800);
  });
  rr(12, 220, 366, 280, 12); ctx.fillStyle = '#fff'; ctx.fill();
  label('各车间隐患数', 28, 248, 15, '#303133', 'left', 700);
  const vals = [12, 19, 41, 16, 9, 22], nm = ['一', '二', '三', '四', '五', '仓'];
  vals.forEach((v, i) => {
    const bp = E.outCubic(prog(u, .5 + i * .08, 1.2 + i * .08)), bh = v * 4.6 * bp;
    ctx.fillStyle = i === 2 ? '#ff8a3d' : '#5b8cff'; rr(40 + i * 56, 470 - bh, 30, bh, 4); ctx.fill();
    label(nm[i], 55 + i * 56, 486, 12, '#909399', 'center', 400);
  });
  rr(12, 512, 366, 230, 12); ctx.fillStyle = '#fff'; ctx.fill();
  label('月度趋势', 28, 540, 15, '#303133', 'left', 700);
  const ln = [30, 26, 34, 22, 18, 20, 14, 12, 15, 10, 9, 7], lp = E.inOutSine(prog(u, .8, 2.2));
  ctx.strokeStyle = '#2f6bff'; ctx.lineWidth = 2.5; ctx.beginPath();
  ln.forEach((v, i) => { if (i / 11 > lp) return; const x = 34 + i * 29, y = 570 + (1 - v / 36) * 150; i ? ctx.lineTo(x, y) : ctx.moveTo(x, y); });
  ctx.stroke();
  rr(12, 754, 366, 70, 12); ctx.fillStyle = '#eef3ff'; ctx.fill();
  const q = '三车间隐患最多，主要是用电与消防';
  label('AI：' + [...q].slice(0, Math.floor(clamp((u - 2.4) / 1.2) * q.length)).join(''), 28, 789, 14, '#2f6bff', 'left', 600);
}

// ---------------- 镜头：成果四宫格（AI 生成的不是图，是真系统） ----------------
function resultsScene(items, cap) {
  return u => {
    darkStage(u, C.violet);
    const cw = VERT ? 860 : 600, ch = cw * 9 / 16, gy = 50;
    const cols = VERT ? 1 : 2;
    if (cap) txt(cap, CX, VERT ? 300 : 232, { size: VERT ? 52 : 46, weight: 800, u: u - .3, stagger: .03, glow: 16, grad: ['#ffffff', '#bfefff', '#ffffff'] });
    items.forEach(([name, lab, col], i) => {
      const r = Math.floor(i / cols), c = i % cols;
      const tx = VERT ? CX - cw / 2 : (c === 0 ? CX - cw - 22 : CX + 22);
      const ty = VERT ? 380 + r * (ch + gy) : 290 + r * (ch + gy);
      const p = E.outBack(prog(u, .2 + i * .25, .8 + i * .25));
      if (p <= 0) return;
      const hi = Math.floor((u - 2.2) / 1.1) === i && u > 2.2;
      const sc = (p * .9 + .1) * (hi ? 1.04 : 1);
      ctx.save(); ctx.translate(tx + cw / 2, ty + ch / 2); ctx.scale(sc, sc); ctx.translate(-(tx + cw / 2), -(ty + ch / 2));
      shotCard(IMG[name], 0, 0, 1920, 1080, tx, ty, cw, ch, 14, col, clamp(p));
      if (hi) { rr(tx - 6, ty - 6, cw + 12, ch + 12, 18); ctx.strokeStyle = col; ctx.lineWidth = 4; ctx.shadowColor = col; ctx.shadowBlur = 30; ctx.stroke(); }
      ctx.restore();
      pill(lab, tx + cw / 2, ty + ch, col, 20, clamp(p), '#06101e');
    });
  };
}

// ---------------- 镜头：生成后继续对话修改 ----------------
function chatEditScene() {
  return u => {
    background(u, C.violet, C.cyan, 1); dust(u, 80, .4, C.violet);
    const L = 180, T = 230;
    glass(L, T, 820, 600, 22, E.outCubic(prog(u, 0, .4)), C.violet);
    label('对话修改', L + 34, T + 40, 22, '#fff', 'left', 700);
    const q = '隐患等级加一个「重大」选项，再加个「整改期限」字段';
    const qa = E.outBack(prog(u, .3, .7));
    if (qa > 0) {
      ctx.save(); ctx.translate(L + 790, T + 120); ctx.scale(qa, qa);
      rr(-700, -34, 700, 68, 22); ctx.fillStyle = hexA(C.blue, .85); ctx.fill();
      const n = Math.floor(clamp((u - .5) / 1.0) * [...q].length);
      label([...q].slice(0, n).join(''), -676, 0, 22, '#fff', 'left', 500); ctx.restore();
    }
    const aa = E.outCubic(prog(u, 1.7, 2.1));
    if (aa > 0) {
      ctx.save(); ctx.globalAlpha = aa;
      rr(L + 30, T + 190, 620, 250, 22); ctx.fillStyle = 'rgba(255,255,255,.08)'; ctx.fill(); ctx.strokeStyle = hexA(C.violet, .6); ctx.stroke();
      label('好的，已修改 2 处，差异如下：', L + 56, T + 228, 21, '#fff', 'left', 600);
      [['+ 隐患等级 · 新增选项「重大」', C.green], ['+ 新增字段「整改期限」· 日期', C.green], ['审批流已同步：重大隐患 → 安全总监', C.cyan]].forEach(([s, c], i) => {
        const la = E.outCubic(prog(u, 2.1 + i * .3, 2.4 + i * .3));
        label(s, L + 56, T + 284 + i * 48, 20, c, 'left', 600, la);
      });
      ctx.restore();
    }
    // 右侧表单卡片
    const fa = E.outCubic(prog(u, .2, .7));
    const FX = 1100, FY = 230;
    ctx.save(); ctx.globalAlpha = fa;
    rr(FX, FY, 600, 600, 18); ctx.fillStyle = '#fff'; ctx.fill();
    label('隐患登记表', FX + 30, FY + 40, 22, '#303133', 'left', 700);
    const rows = ['隐患编号', '隐患标题', '隐患等级', '发现时间', '整改责任人', '整改期限'];
    rows.forEach((r, i) => {
      const isNew = i === 5; const na = isNew ? E.outBack(prog(u, 2.5, 2.9)) : 1;
      if (na <= 0) return;
      const yy = FY + 80 + i * 82;
      ctx.save(); ctx.globalAlpha *= clamp(na);
      if (isNew || (i === 2 && u > 2.2)) { rr(FX + 18, yy - 8, 564, 74, 10); ctx.fillStyle = 'rgba(103,194,58,.12)'; ctx.fill(); ctx.strokeStyle = '#67c23a'; ctx.lineWidth = 1.5; ctx.stroke(); }
      label(r, FX + 30, yy + 8, 15, '#606266', 'left', 600);
      rr(FX + 30, yy + 22, 540, 34, 6); ctx.strokeStyle = '#dcdfe6'; ctx.lineWidth = 1; ctx.stroke();
      label(i === 2 ? (u > 2.2 ? '一般 / 较大 / 重大' : '一般 / 较大') : i === 5 ? '请选择日期' : '请输入', FX + 44, yy + 39, 14, '#a8abb2', 'left', 400);
      if ((i === 2 && u > 2.2) || isNew) pill('新', FX + 545, yy + 8, '#67c23a', 12);
      ctx.restore();
    });
    ctx.restore();
    headline(u, 3.0, 4.5, null, '生成后，接着聊着改', '改字段、改流程，一句话同步', { y: 935, size: 52 });
  };
}

// ---------------- 镜头：审批流转（单据在节点间流动） ----------------
function journeyScene(cap) {
  return u => {
    darkStage(u, C.violet);
    const Y = 520;
    const N = [[260, Y, '提交', '巡检员 · 张三'], [600, Y, '部门负责人', '审核'], [920, Y, '隐患等级？', '条件分支', 'd'],
      [1260, Y - 170, '安全总监', '重大隐患'], [1260, Y + 170, '安全员 · 复核', '一般隐患'], [1620, Y, '整改完成', '自动归档']];
    const E2 = [[0, 1], [1, 2], [2, 3], [2, 4], [3, 5], [4, 5]];
    const path = [0, 1, 2, 4, 5];
    const T0 = .9, SEG = 1.25;
    const prg = clamp((u - T0) / SEG, 0, path.length - 1);
    ctx.save(); ctx.globalAlpha = E.outCubic(prog(u, 0, .5));
    E2.forEach(([a, b]) => {
      const A = N[a], B = N[b];
      const on = path.indexOf(b) >= 0 && path.indexOf(a) >= 0 && prg >= path.indexOf(b);
      ctx.strokeStyle = on ? hexA(C.cyan, .9) : 'rgba(140,170,255,.25)'; ctx.lineWidth = on ? 4 : 2;
      ctx.setLineDash(on ? [] : [8, 8]);
      ctx.beginPath(); ctx.moveTo(A[0], A[1]); if (A[1] !== B[1]) ctx.lineTo(A[0] + (B[0] - A[0]) * .5, B[1]); ctx.lineTo(B[0], B[1]); ctx.stroke();
    });
    ctx.setLineDash([]);
    N.forEach((n, i) => {
      const k = path.indexOf(i), passed = k >= 0 && prg >= k;
      const pop = k >= 0 ? E.outBack(prog(u, T0 + k * SEG - .1, T0 + k * SEG + .3)) : 0;
      const sc = 1 + .12 * Math.sin(clamp(pop) * Math.PI);
      ctx.save(); ctx.translate(n[0], n[1]); ctx.scale(sc, sc);
      if (n[4] === 'd') { ctx.rotate(Math.PI / 4); rr(-56, -56, 112, 112, 14); ctx.rotate(-Math.PI / 4); }
      else rr(-130, -50, 260, 100, 18);
      ctx.fillStyle = passed ? 'rgba(20,60,90,.92)' : 'rgba(14,20,40,.9)'; ctx.fill();
      ctx.lineWidth = 2; ctx.strokeStyle = passed ? C.cyan : 'rgba(140,170,255,.35)'; ctx.stroke();
      label(n[2], 0, n[4] === 'd' ? -10 : -12, n[4] === 'd' ? 19 : 22, '#fff', 'center', 700);
      label(n[3], 0, n[4] === 'd' ? 18 : 18, 15, passed ? hexA(C.cyan, .95) : 'rgba(190,205,240,.6)', 'center', 500);
      ctx.restore();
      if (passed && n[4] !== 'd' && i !== path[path.length - 1]) checkIcon(n[0] + 118, n[1] - 44, 16, C.green, clamp(pop));
    });
    // 单据
    const ki = Math.floor(prg), kf = E.inOutCubic(prg - ki);
    const A = N[path[ki]], B = N[path[Math.min(ki + 1, path.length - 1)]];
    let dx, dy;
    if (A[1] !== B[1]) { const mx = A[0] + (B[0] - A[0]) * .5; if (kf < .5) { dx = lerp(A[0], mx, kf * 2); dy = A[1]; } else { dx = mx; dy = lerp(A[1], B[1], (kf - .5) * 2); if (kf > .75) { dx = lerp(mx, B[0], (kf - .75) * 4); dy = B[1]; } } }
    else { dx = lerp(A[0], B[0], kf); dy = A[1]; }
    glowDot(dx, dy - 84, 120, C.gold, .5);
    ctx.save(); ctx.translate(dx, dy - 84);
    rr(-70, -24, 140, 48, 10); ctx.fillStyle = '#fff'; ctx.fill(); ctx.strokeStyle = C.gold; ctx.lineWidth = 2; ctx.stroke();
    label('隐患整改单', 0, 0, 16, '#303133', 'center', 700); ctx.restore();
    // 通知
    [[T0 + SEG * .7, 600, Y + 120, '待办已推送 · 手机即可审批'], [T0 + SEG * 2.7, 1260, Y + 290, '抄送安全部 · 超时自动催办'], [T0 + SEG * 3.8, 1620, Y + 120, '全程留痕 · 可追溯']].forEach(([t, x, y, s]) => {
      const a = env(u, t, 99, .35, .1);
      if (a <= 0) return;
      ctx.save(); ctx.globalAlpha = a; ctx.translate(x, y + (1 - E.outCubic(prog(u, t, t + .4))) * 20);
      ctx.font = font(17, 600); const w = ctx.measureText(s).width + 50;
      rr(-w / 2, -22, w, 44, 22); ctx.fillStyle = hexA(C.violet, .35); ctx.fill(); ctx.strokeStyle = hexA(C.violet, .9); ctx.lineWidth = 1.5; ctx.stroke();
      label('🔔 ' + s, 0, 0, 17, '#fff', 'center', 600); ctx.restore();
    });
    ctx.restore();
    if (cap) captionPill(u, ...cap);
  };
}

// ---------------- 镜头：整改闭环 ----------------
function loopScene(cap) {
  return u => {
    background(u, C.green, C.cyan, .9); dust(u, 90, .45, C.green);
    const cx = CX, cy = 545, R = 262;
    const ST = [['发现', '手机拍照'], ['登记', '自动编号'], ['审批', '分级流转'], ['整改', '责任到人'], ['复核', '拍照验收'], ['关闭', '归档留痕']];
    const T0 = .6, SEG = .95;
    const prg = clamp((u - T0) / SEG, 0, ST.length);
    ctx.save(); ctx.globalAlpha = E.outCubic(prog(u, 0, .4));
    ctx.lineWidth = 6; ctx.strokeStyle = 'rgba(255,255,255,.08)'; ctx.beginPath(); ctx.arc(cx, cy, R, 0, 7); ctx.stroke();
    const a0 = -Math.PI / 2, a1 = a0 + prg / ST.length * Math.PI * 2;
    const g = ctx.createLinearGradient(cx - R, cy - R, cx + R, cy + R); g.addColorStop(0, C.cyan); g.addColorStop(1, C.green);
    ctx.strokeStyle = g; ctx.shadowColor = C.green; ctx.shadowBlur = 24; ctx.beginPath(); ctx.arc(cx, cy, R, a0, a1); ctx.stroke(); ctx.shadowBlur = 0;
    glowDot(cx + Math.cos(a1) * R, cy + Math.sin(a1) * R, 110, '#ffffff', .8);
    ST.forEach(([t, s], i) => {
      const a = a0 + i / ST.length * Math.PI * 2;
      const x = cx + Math.cos(a) * R, y = cy + Math.sin(a) * R;
      const on = prg >= i;
      const pop = E.outBack(prog(u, T0 + i * SEG - .1, T0 + i * SEG + .3));
      ctx.save(); ctx.translate(x, y); ctx.scale(.8 + .2 * clamp(pop) + .15 * Math.sin(clamp(pop) * Math.PI), .8 + .2 * clamp(pop) + .15 * Math.sin(clamp(pop) * Math.PI));
      ctx.beginPath(); ctx.arc(0, 0, 46, 0, 7); ctx.fillStyle = on ? hexA(C.green, .9) : 'rgba(20,30,50,.95)'; ctx.fill();
      ctx.lineWidth = 2; ctx.strokeStyle = on ? '#fff' : 'rgba(140,200,180,.4)'; ctx.stroke();
      label(t, 0, 0, 22, on ? '#04140c' : '#9bb', 'center', 800); ctx.restore();
      const ox = Math.cos(a) * 92, oy = Math.sin(a) * 76;
      label(s, x + ox, y + oy, 19, on ? '#dfffee' : 'rgba(180,220,200,.4)', 'center', 600);
    });
    const ca = E.outCubic(prog(u, T0 + ST.length * SEG - .4, T0 + ST.length * SEG + .2));
    txt('闭环', cx, cy - 20, { size: 96, weight: 900, u: u - T0 - ST.length * SEG + .4, glow: 30, grad: ['#ffffff', '#b6ffd9', '#ffffff'] });
    label('每一条隐患都有结果', cx, cy + 60, 24, 'rgba(210,255,230,.85)', 'center', 500, ca);
    // 超期提醒
    const ra = env(u, T0 + 3 * SEG + .2, 99, .3, .1);
    if (ra > 0) {
      const a = a0 + 3 / ST.length * Math.PI * 2, x = cx + Math.cos(a) * R + 210, y = cy + Math.sin(a) * R + 10;
      ctx.save(); ctx.globalAlpha = ra * (.75 + .25 * Math.sin(u * 8));
      rr(x - 130, y - 24, 260, 48, 24); ctx.fillStyle = 'rgba(255,90,60,.25)'; ctx.fill(); ctx.strokeStyle = '#ff7a50'; ctx.lineWidth = 1.5; ctx.stroke();
      label('⏰ 超期自动提醒', x, y, 18, '#ffd6c8', 'center', 700); ctx.restore();
    }
    ctx.restore();
    if (cap) captionPill(u, ...cap);
  };
}

// ---------------- 看板：真实仪表盘编辑器 + 数据填充 ----------------
const DW = D2.dashWidgets || { '指标卡': [641, 247, 291, 175], '柱状图': [913, 489, 583, 351], '折线图': [641, 841, 583, 351] };
function dashFill(u, cam, t0) {
  const p = prog(u, t0, t0 + .5);
  if (p <= 0) return;
  const inner = (r) => { const [x, y] = cam.map(r[0] + 10, r[1] + 42); return [x, y, (r[2] - 20) * cam.k, (r[3] - 52) * cam.k]; };
  ctx.save(); ctx.globalAlpha = p;
  // 指标卡
  let [x, y, w, h] = inner(DW['指标卡']);
  ctx.fillStyle = '#fff'; ctx.fillRect(x, y, w, h);
  const v = Math.round(128 * E.outCubic(prog(u, t0, t0 + 1.4)));
  label('本月隐患（项）', x + 14 * cam.k, y + 22 * cam.k, 13 * cam.k, '#909399', 'left', 500);
  label(String(v), x + 14 * cam.k, y + 72 * cam.k, 46 * cam.k, '#2f6bff', 'left', 800);
  label('整改率 96.4%', x + w - 14 * cam.k, y + 76 * cam.k, 13 * cam.k, '#67c23a', 'right', 700);
  // 柱状图
  [x, y, w, h] = inner(DW['柱状图']);
  ctx.fillStyle = '#fff'; ctx.fillRect(x, y, w, h);
  const vals = [12, 19, 41, 16, 9, 22], names = ['一车间', '二车间', '三车间', '四车间', '五车间', '仓储区'];
  const bw = w / vals.length;
  vals.forEach((vv, i) => {
    const bp = E.outCubic(prog(u, t0 + .2 + i * .08, t0 + .9 + i * .08));
    const bh = vv / 45 * (h - 50 * cam.k) * bp, bx = x + i * bw + bw * .25, by = y + h - 28 * cam.k;
    ctx.fillStyle = i === 2 ? '#ff8a3d' : '#5b8cff'; ctx.fillRect(bx, by - bh, bw * .5, bh);
    label(names[i], bx + bw * .25, by + 14 * cam.k, 11 * cam.k, '#909399', 'center', 400);
  });
  // 折线图
  [x, y, w, h] = inner(DW['折线图']);
  ctx.fillStyle = '#fff'; ctx.fillRect(x, y, w, h);
  const ln = [30, 26, 34, 22, 18, 20, 14, 12, 15, 10, 9, 7];
  const lp = E.inOutSine(prog(u, t0 + .3, t0 + 1.6));
  ctx.strokeStyle = '#2f6bff'; ctx.lineWidth = 2.5 * cam.k; ctx.beginPath();
  ln.forEach((vv, i) => { if (i / (ln.length - 1) > lp) return; const px = x + 20 * cam.k + i * (w - 40 * cam.k) / (ln.length - 1), py = y + 20 * cam.k + (1 - vv / 36) * (h * .7); i ? ctx.lineTo(px, py) : ctx.moveTo(px, py); });
  ctx.stroke();
  label('月度隐患趋势', x + 14 * cam.k, y + 14 * cam.k, 12 * cam.k, '#909399', 'left', 500);
  ctx.restore();
}
function dashScene(opt = {}) {
  const S = D2.dash || [];
  const back = D2.dashBack || [442, 198, 87, 26];
  const wc = n => { const r = DW[n]; return [r[0] + r[2] / 2, r[1] + Math.min(r[3], 300) / 2]; };
  const T = opt.t || [1.0, 3.0, 5.0];
  const drags = S.map((d, i) => ({ t0: T[i], t1: T[i] + .9, from: center(d.src), to: wc(d.name), ghost: [d.src[2] * .9, d.src[3] * .6], text: d.name,
    slot: [DW[d.name][0], DW[d.name][1], DW[d.name][2], Math.min(DW[d.name][3], 300)] }));
  const shots = [[0, 'dash0'], [T[0] + .95, 'dash1'], [T[1] - .55, 'dash1b'], [T[1] + .95, 'dash2'], [T[2] - .55, 'dash2b'], [T[2] + .95, 'dash3']];
  const cb = center(back);
  const cur = [[.5, 1100, 760], [T[0], ...center(S[0].src)], [T[0] + .9, ...wc(S[0].name)], [T[1] - .6, ...cb], [T[1], ...center(S[1].src)], [T[1] + .9, ...wc(S[1].name)],
    [T[2] - .6, ...cb], [T[2], ...center(S[2].src)], [T[2] + .9, ...wc(S[2].name)]];
  const fillAt = opt.fillAt ?? T[2] + 1.5;
  return realScene({
    title: '仪表盘编辑', tint: C.cyan, shots,
    cam: opt.cam || [[0, 960, 540, .95], [.9, 860, 520, 1.2], [T[2] + 1.2, 860, 560, 1.2], [fillAt + .6, 1000, 600, 1.05]],
    cursor: cur, cursorHold: .3,
    clicks: [[T[1] - .65, ...cb], [T[2] - .65, ...cb]],
    drags, badge: opt.badge, captions: opt.captions,
    overlay: (u, cam) => dashFill(u, cam, fillAt),
  });
}

// ---------------- 对比：以前 vs 现在 ----------------
function oldArt(kind, x, y, w, h, u) {
  ctx.save(); ctx.translate(x, y);
  if (kind === 'paper') {
    for (let i = 0; i < 4; i++) {
      ctx.save(); ctx.translate(w / 2 + (i - 1.5) * 30, h / 2 + (i - 1.5) * 10); ctx.rotate((i - 1.5) * .09 + Math.sin(u * 2 + i) * .01);
      rr(-170, -200, 340, 400, 6); ctx.fillStyle = '#e9e4d6'; ctx.fill(); ctx.strokeStyle = '#b9b2a0'; ctx.stroke();
      ctx.fillStyle = '#9d968a'; for (let k = 0; k < 10; k++) ctx.fillRect(-140, -160 + k * 32, 200 + rnd(k + i) * 80, 5);
      ctx.restore();
    }
    ctx.save(); ctx.translate(w / 2 + 90, h / 2 + 90); ctx.rotate(-.3); ctx.strokeStyle = 'rgba(210,40,40,.8)'; ctx.lineWidth = 4;
    ctx.beginPath(); ctx.arc(0, 0, 60, 0, 7); ctx.stroke(); label('待签字', 0, 0, 24, 'rgba(210,40,40,.9)', 'center', 900); ctx.restore();
  } else if (kind === 'chat') {
    const msgs = [['@所有人 隐患整改单签了没？', 0], ['领导出差了，等回来', 1], ['表格发我一下，找不到了', 0], ['哪个版本是最新的？？', 1], ['??', 0]];
    msgs.forEach(([m, side], i) => {
      const a = E.outCubic(prog(u, .2 + i * .35, .5 + i * .35)); if (a <= 0) return;
      ctx.save(); ctx.globalAlpha = a; ctx.font = font(22, 500);
      const tw = ctx.measureText(m).width + 40, yy = 40 + i * 92;
      const bx = side ? w - 40 - tw : 40;
      rr(bx, yy, tw, 62, 12); ctx.fillStyle = side ? '#95ec69' : '#ffffff'; ctx.fill();
      label(m, bx + 20, yy + 31, 22, '#222', 'left', 500); ctx.restore();
    });
  } else if (kind === 'excel') {
    ctx.fillStyle = '#fff'; ctx.fillRect(20, 20, w - 40, h - 40);
    ctx.strokeStyle = '#c8d0c8'; ctx.lineWidth = 1;
    for (let r = 0; r <= 12; r++) { ctx.beginPath(); ctx.moveTo(20, 20 + r * (h - 40) / 12); ctx.lineTo(w - 20, 20 + r * (h - 40) / 12); ctx.stroke(); }
    for (let c = 0; c <= 6; c++) { ctx.beginPath(); ctx.moveTo(20 + c * (w - 40) / 6, 20); ctx.lineTo(20 + c * (w - 40) / 6, h - 20); ctx.stroke(); }
    ctx.fillStyle = '#1e7145'; ctx.fillRect(20, 20, w - 40, (h - 40) / 12);
    for (let r = 1; r < 12; r++) for (let c = 0; c < 6; c++) {
      const err = (r * 7 + c) % 17 === 3;
      label(err ? '#REF!' : String(Math.floor(rnd(r * 9 + c) * 900)), 30 + c * (w - 40) / 6, 20 + (r + .5) * (h - 40) / 12, 16, err ? '#d00' : '#333', 'left', err ? 800 : 400);
    }
    ctx.save(); ctx.translate(w - 110, h - 90); ctx.beginPath(); ctx.arc(0, 0, 60, 0, 7); ctx.fillStyle = 'rgba(20,20,30,.85)'; ctx.fill();
    label('23:47', 0, 0, 26, '#ff6b6b', 'center', 800); ctx.restore();
  } else if (kind === 'wait') {
    ctx.fillStyle = '#f3f3f3'; rr(60, 30, w - 120, h - 60, 12); ctx.fill();
    label('开发排期表', 90, 70, 24, '#333', 'left', 800);
    ['需求调研 · 2 周', '原型确认 · 2 周', '开发 · 6 周', '测试上线 · 2 周', '需求变更 · 重新排期'].forEach((s, i) => {
      const bw = [140, 140, 400, 140, 260][i], bx = 90 + [0, 140, 280, 680, 280][i] * (w - 220) / 820;
      ctx.fillStyle = i === 4 ? '#e06666' : '#9aa7b8'; rr(bx, 110 + i * 62, bw * (w - 220) / 820, 40, 6); ctx.fill();
      label(s, bx + 10, 130 + i * 62, 17, '#fff', 'left', 700);
    });
  }
  ctx.restore();
}
function compareScene(pairs, per = 3.5) {
  return u => {
    const k = Math.min(Math.floor(u / per), pairs.length - 1), pu = u - k * per;
    const [old, oldT, newT, draw] = pairs[k];
    const split = E.inOutCubic(prog(pu, .9, 1.5));
    const midX = lerp(W, CX, split);
    // 左：以前（偏红、去饱和）
    ctx.fillStyle = '#120608'; ctx.fillRect(0, 0, W, H);
    const rg = ctx.createRadialGradient(CX * .5, CY, 0, CX * .5, CY, 900); rg.addColorStop(0, 'rgba(160,30,40,.35)'); rg.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = rg; ctx.fillRect(0, 0, W, H);
    const lw = lerp(W, CX, split);
    ctx.save(); ctx.beginPath(); ctx.rect(0, 0, lw, H); ctx.clip();
    ctx.save(); ctx.filter = 'saturate(.55)';
    const ax = lerp(CX - 420, CX * .5 - 380, split);
    oldArt(old, ax, 260, 760, 520, pu);
    ctx.restore();
    label('以前', lerp(CX, CX * .5, split), 210, 34, '#ff8a8a', 'center', 800);
    txt(oldT, lerp(CX, CX * .5, split), 860, { size: 40, weight: 700, u: pu - .1, color: '#ffd0d0', stagger: .02 });
    ctx.restore();
    // 右：现在
    if (split > 0) {
      ctx.save(); ctx.beginPath(); ctx.rect(midX, 0, W - midX, H); ctx.clip();
      background(u, C.blue, C.cyan, 1);
      const nx = CX + CX * .5;
      label('现在', nx, 210, 34, C.cyan, 'center', 800);
      draw(pu, nx, 520);
      txt(newT, nx, 860, { size: 40, weight: 700, u: pu - 1.3, stagger: .02, glow: 16, grad: ['#ffffff', '#bfefff', '#ffffff'] });
      ctx.restore();
      ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.fillStyle = hexA(C.cyan, .9); ctx.fillRect(midX - 2, 0, 4, H);
      glowDot(midX, CY, 300, C.cyan, .5); ctx.restore();
    }
  };
}
const cropCard = (name, sx, sy, sw, sh, w, overlay) => (pu, x, y) => {
  const h = w * sh / sw, p = E.outBack(prog(pu, 1.2, 1.7));
  ctx.save(); ctx.translate(x, y); ctx.scale(.85 + .15 * clamp(p), .85 + .15 * clamp(p)); ctx.translate(-x, -y);
  shotCard(IMG[name], sx, sy, sw, sh, x - w / 2, y - h / 2, w, h, 14, C.cyan, clamp(p));
  if (overlay && p > .5) {
    const k = w / sw, dx = x - w / 2, dy = y - h / 2;
    ctx.save(); rr(dx, dy, w, h, 14); ctx.clip();
    overlay(pu, { k, map: (px, py) => [dx + (px - sx) * k, dy + (py - sy) * k] });
    ctx.restore();
  }
  ctx.restore();
  checkIcon(x + w / 2 - 6, y - h / 2 + 6, 22, C.green, clamp(p));
};
const phoneCard = (pu, x, y) => {
  const p = E.outBack(prog(pu, 1.2, 1.7));
  ctx.save(); ctx.globalAlpha = clamp(p);
  phoneFrame(x, y + 20, .62, () => { screenImg('m_form'); submitBar(pu, 2.6); toast(prog(pu, 2.8, 3.5), '提交成功'); });
  ctx.restore();
};

// ---------------- 结尾行动号召（与二维码同屏，文字避开二维码位） ----------------
function ctaScene(title, sub, chips = [], opt = {}) {
  return u => {
    background(u, opt.tint || C.blue, C.violet, 1);
    starfield(u, u * 60, 500, 0);
    if (VERT) {
      txt(title, CX, 640, { size: 76, weight: 900, u: u - .1, stagger: .05, glow: 28, grad: ['#ffffff', '#9ff3ff', '#c8b8ff', '#ffffff'] });
      if (sub) txt(sub, CX, 740, { size: 34, weight: 500, u: u - .5, stagger: .02, color: 'rgba(210,230,255,.9)' });
      chips.forEach((c, i) => pill(c, CX + (i - (chips.length - 1) / 2) * 250, 850, hexA(C.cyan, .2), 24, E.outCubic(prog(u, .9 + i * .15, 1.3 + i * .15)), '#dff8ff'));
      return;
    }
    const x = 180;
    txt(title, x, 430, { size: opt.size || 84, weight: 900, u: u - .1, stagger: .045, glow: 28, align: 'left', grad: ['#ffffff', '#9ff3ff', '#c8b8ff', '#ffffff'] });
    if (sub) txt(sub, x, 540, { size: 34, weight: 500, u: u - .5, stagger: .02, align: 'left', color: 'rgba(210,230,255,.9)' });
    let cx0 = x;
    chips.forEach((c, i) => {
      ctx.font = font(24, 700); const w = ctx.measureText(c).width + 24 * 1.6;
      pill(c, cx0 + w / 2, 650, hexA(C.cyan, .2), 24, E.outCubic(prog(u, .9 + i * .15, 1.3 + i * .15)), '#dff8ff');
      cx0 += w + 18;
    });
    // 指向二维码
    const aa = env(u, 1.6, 99, .4, .1);
    if (aa > 0) {
      ctx.save(); ctx.globalAlpha = aa;
      for (let k = 0; k < 3; k++) {
        const ph = ((u * 1.6 - k * .25) % 1 + 1) % 1;
        ctx.globalAlpha = aa * (1 - Math.abs(ph - .5) * 2);
        label('›', 1380 + k * 36, SLOT.qr.y + SLOT.qr.h / 2, 70, C.cyan, 'center', 300);
      }
      ctx.restore();
    }
  };
}

// ---------------- 预留位：Logo 干净区、二维码引导框、结尾空白 ----------------
// Logo 干净区：顶部一条柔和深色带（暗场景里看不出来，亮页面上 Logo 也始终落在干净深色底上）
const TOP_BAND = SLOT.logo.y + SLOT.logo.h + 16;
function logoPlate() {
  const g = ctx.createLinearGradient(0, 0, 0, TOP_BAND + 80);
  const k = TOP_BAND / (TOP_BAND + 80);
  g.addColorStop(0, 'rgba(4,7,15,.95)'); g.addColorStop(k, 'rgba(4,7,15,.9)'); g.addColorStop(k + (1 - k) * .5, 'rgba(4,7,15,.35)'); g.addColorStop(1, 'rgba(4,7,15,0)');
  ctx.fillStyle = g; ctx.fillRect(0, 0, W, TOP_BAND + 80);
}
function qrSlot(q, out) {
  const Q = SLOT.qr, cx = Q.x + Q.w / 2, cy = Q.y + Q.h / 2;
  const a = 1 - out;
  if (a <= 0) return;
  ctx.save(); ctx.globalAlpha = a;
  // 流入：光点从四周流向二维码位
  const fp = prog(q, 0, 1.1);
  if (fp < 1) {
    ctx.save(); ctx.globalCompositeOperation = 'lighter';
    for (let i = 0; i < 90; i++) {
      const ang = rnd(i) * Math.PI * 2, d0 = 500 + rnd(i + 1) * 700;
      const tt = clamp(fp * 1.3 - rnd(i + 2) * .3);
      if (tt <= 0 || tt >= 1) continue;
      const e = E.inCubic(tt);
      const sw = Math.sin(e * Math.PI) * 160 * (rnd(i + 3) - .5);
      const x = cx + Math.cos(ang) * d0 * (1 - e) + Math.cos(ang + 1.57) * sw, y = cy + Math.sin(ang) * d0 * (1 - e) + Math.sin(ang + 1.57) * sw;
      const x2 = cx + Math.cos(ang) * d0 * (1 - E.inCubic(clamp(tt - .06))), y2 = cy + Math.sin(ang) * d0 * (1 - E.inCubic(clamp(tt - .06)));
      ctx.strokeStyle = hexA(i % 3 ? C.cyan : C.violet, .8 * (1 - tt * .5)); ctx.lineWidth = 2;
      ctx.beginPath(); ctx.moveTo(x2, y2); ctx.lineTo(x, y); ctx.stroke();
    }
    ctx.restore();
  }
  const bp = E.outBack(prog(q, .55, 1.15));
  if (bp > 0) {
    const s = clamp(bp, 0, 1.2);
    ctx.save(); ctx.translate(cx, cy); ctx.scale(s, s);
    // 外发光
    ctx.shadowColor = hexA(C.cyan, .7); ctx.shadowBlur = 50 + 14 * Math.sin(q * 3);
    rr(-Q.w / 2, -Q.h / 2, Q.w, Q.h, 10); ctx.fillStyle = '#ffffff'; ctx.fill(); ctx.shadowBlur = 0;
    // 四角取景框（在白色区域外侧）
    const m = 20 + 5 * Math.sin(q * 4), L = 46, hw = Q.w / 2 + m, hh = Q.h / 2 + m;
    ctx.strokeStyle = C.cyan; ctx.lineWidth = 5; ctx.lineCap = 'round';
    [[-1, -1], [1, -1], [1, 1], [-1, 1]].forEach(([sx, sy]) => {
      ctx.beginPath(); ctx.moveTo(sx * hw, sy * (hh - L)); ctx.lineTo(sx * hw, sy * hh); ctx.lineTo(sx * (hw - L), sy * hh); ctx.stroke();
    });
    // 沿外框跑动的光点
    const per = (q * .35) % 1, P = 2 * (Q.w + Q.h) + 16 * m;
    let d = per * P; const pw = Q.w + 2 * m, ph = Q.h + 2 * m;
    let px, py;
    if (d < pw) { px = -pw / 2 + d; py = -ph / 2; } else if ((d -= pw) < ph) { px = pw / 2; py = -ph / 2 + d; }
    else if ((d -= ph) < pw) { px = pw / 2 - d; py = ph / 2; } else { d -= pw; px = -pw / 2; py = ph / 2 - Math.min(d, ph); }
    ctx.restore();
    glowDot(cx + px * s, cy + py * s, 60, C.cyan, .9 * clamp(bp));
    const la = E.outCubic(prog(q, 1.0, 1.5));
    label('扫码了解更多', cx, Q.y + Q.h + 66, VERT ? 34 : 28, '#ffffff', 'center', 700, la);
    label('SCAN  TO  LEARN  MORE', cx, Q.y + Q.h + (VERT ? 110 : 104), VERT ? 16 : 14, hexA(C.cyan, .8), 'center', 600, la);
  }
  ctx.restore();
}

// ---------------- 片单 ----------------
const HOME_IN = D2.homeInput || [308, 280, 591, 36], HOME_BTN = D2.homeBtn || [947, 291, 73, 14];
const INS_IN = D2.insightInput || [735, 479, 718, 56];
const PROMPT2 = '帮我搭一套工厂安全隐患排查系统，要有整改审批和月度看板';
const homeAI = (cap) => realScene({
  title: '工作台', shots: [[0, 'home'], [3.6, 'home_typed']],
  cam: [[0, 960, 540, .95], [1.0, 700, 360, 1.55], [4.6, 700, 360, 1.55], [5.6, 760, 380, 1.75]],
  cursor: [[.6, 1100, 700], [1.2, HOME_IN[0] + 120, HOME_IN[1] + 18], [3.7, HOME_IN[0] + 120, HOME_IN[1] + 18], [4.4, ...center(HOME_BTN)], [5.2, ...center(HOME_BTN)]],
  clicks: [[1.25, HOME_IN[0] + 120, HOME_IN[1] + 18], [4.5, ...center(HOME_BTN), C.violet]],
  type: [{ t0: 1.4, t1: 3.5, rect: [HOME_IN[0] + 22, HOME_IN[1], HOME_IN[2] - 40, HOME_IN[3]], text: PROMPT2, size: 13, until: 3.6, indent: 4 }],
  captions: cap ? [cap] : [],
});
const insightReal = (cap) => realScene({
  title: 'AI 问数', tint: C.cyan, shots: [[0, 'insight']],
  cam: [[0, 960, 540, .95], [.9, 1090, 520, 1.45]],
  cursor: [[.5, 1300, 800], [1.0, INS_IN[0] + 200, INS_IN[1] + 28], [2.6, INS_IN[0] + 200, INS_IN[1] + 28], [3.1, INS_IN[0] + INS_IN[2] - 18, INS_IN[1] + INS_IN[3] - 14]],
  clicks: [[1.05, INS_IN[0] + 200, INS_IN[1] + 28], [3.2, INS_IN[0] + INS_IN[2] - 18, INS_IN[1] + INS_IN[3] - 14, C.cyan]],
  type: [{ t0: 1.2, t1: 2.7, rect: [INS_IN[0] + 6, INS_IN[1] + 4, INS_IN[2] - 60, 30], text: '本月哪个车间的隐患最多？整改率多少？', size: 14, indent: 10 }],
  captions: cap ? [cap] : [],
});
const formPreview = (cap) => realScene({
  title: '表单预览', shots: [[0, 'form_preview'], [3.4, 'form_preview_filled']],
  cam: [[0, 1300, 330, 1.1], [.9, 1480, 260, 1.6], [4.5, 1480, 270, 1.6]],
  cursor: [[.5, 1200, 500], [1.0, 1480, 162], [2.4, 1480, 162], [2.7, 1480, 340], [3.6, 1480, 340]],
  clicks: [[1.05, 1480, 162], [2.75, 1480, 340]],
  type: [{ t0: 1.2, t1: 2.3, rect: [1362, 143, 251, 37], text: '二号车间配电箱柜门未关闭', size: 14, until: 3.5 },
    { t0: 2.9, t1: 3.4, rect: [1362, 314, 251, 40], text: '巡检发现配电箱柜门敞开…', size: 14, until: 3.5, top: 18 }],
  captions: cap ? [cap] : [],
});
const phoneHomeTap = (o = {}) => phoneScene({
  x: o.x ?? 760, y: CY + 24, s: .8, tilt: -.03,
  screen: u => {
    const sw = o.swap ?? 3.0, ap = o.approve ?? 4.4;
    if (u < sw) { phHome(u, { push: 1.0, tap: 2.3 }); return; }
    approveScreen(u, ap);
    tapAt(285, 808, prog(u, ap, ap + .4));
    toast(prog(u, ap + .3, ap + 1.8), '审批已通过，已通知下一步');
  },
  side: u => bullets(u, o.items || [[1.0, '消息实时推送', '待办不漏、不用催'], [2.5, '手机一键审批', '详情、照片、进度全都有'], [4.6, '下一步自动流转', '通过即通知复核人']], 1130, 380, 130),
  captions: o.captions || [],
});
const phoneFormFill = (o = {}) => phoneScene({
  x: o.x ?? 760, y: CY + 24, s: .8, tilt: .03,
  screen: u => phForm(u, { shoot: o.shoot ?? 1.6, submit: o.submit ?? 3.6 }),
  side: u => bullets(u, o.items || [[.8, '扫码就能填', '不用装 App，微信里直接打开'], [1.8, '拍照上传', '现场照片自动压缩、存档'], [3.8, '提交即推送', '自动流转给负责人']], 1130, 380, 130),
  captions: o.captions || [],
});

const VIDEOS = {
  '01': {
    file: '01-产品总览-30s', type: '产品总览', dur: 30,
    caps: {
      form1: [[1.3, 8.0], '零代码搭建', '拖一拖，表单就搭好了', null],
      form2: [[8.1, 10], null, '所见即所得，马上就能填', null],
      flow: [[.9, 8], '审批流程', '点一点，审批流就配好了', null],
      ai: [[7.0, 10.6], 'AI 生成', '一句话，AI 生成整套系统', null, { y: 860, size: 72 }],
      insight: [[2.6, 6], '数据看板 · AI 问数', '数据一目了然，张口就能问', null, { y: 950, size: 54 }],
    },
    scenes: [
      [0, 2.5, hookScene(['一个平台', { t: '搭起企业所有业务系统', small: true }], { at: [.1, .7] })],
      [2.5, 8.5, seg(scene4, 0, 1.65)],
      [8.5, 13, seg(sceneFlow, 0, 1.75)],
      [13, 18, seg(aiGen, 2.7, 1.55)],
      [18, 21.5, seg(scene6, .6, 1.55)],
      [21.5, 27, ctaScene('一个平台，全部搞定', '表单 · 审批 · 看板 · AI，一站上线', ['零代码', 'AI 生成', '手机可用'])],
    ],
    qr: 21.9, blank: 27,
  },
  '02': {
    file: '02-AI一句话生成系统-45s', type: 'AI 一句话生成系统', dur: 45,
    caps: { ai: [[9.6, 12], 'AI 生成系统', '一句话，AI 生成整套系统', '澄清 → 目录 → 字段 → 审批流 / 打印 / 看板 → 预检发布', { y: 860, size: 72 }] },
    scenes: [
      [0, 4, hookScene(['不写需求文档', '不排开发', '只说一句话'], { at: [.1, 1.2, 2.3], size: 104 })],
      [4, 11, homeAI([.9, 7, '第 1 步', '在工作台输入一句话', '说清楚要管什么、怎么审、看什么数'])],
      [11, 23, aiGen],
      [23, 31, resultsScene([['form8', '业务表单', C.cyan], ['flow3', '审批流程', C.violet], ['dash3', '数据看板', C.gold], ['print0', '打印模板', C.green]],
        '生成的不是图，是能直接用的系统')],
      [31, 35.5, chatEditScene()],
      [35.5, 42, ctaScene('一句话，生成你的系统', '把需求说给 AI 听，剩下的交给平台', ['表单', '审批', '打印', '看板'])],
    ],
    qr: 35.9, blank: 42,
  },
  '03': {
    file: '03-拖拽搭建实操-40s', type: '拖拽搭建实操（教程向）', dur: 40,
    caps: {
      form1: [[1.3, 8.4], '第 1 步', '拖入字段，改个标题', '22 种字段 · 拖拽或双击添加 · 实时生效'],
      form2: [[8.6, 10], '第 2 步', '一键预览', null],
      flow: [[.9, 7.5], '第 3 步', '点一点，配好审批流', '审核节点 · 会签或签 · 条件分支 · 抄送'],
    },
    scenes: [
      [0, 3, hookScene(['零代码', { t: '3 步搭好一张表单 + 审批', small: true }], { at: [.1, .7] })],
      [3, 13, scene4],
      [13, 18.5, formPreview([.6, 5.5, '第 2 步', '预览试填，所见即所得', '字段校验、默认值、必填，填一遍就知道'])],
      [18.5, 25, phoneFormFill({ captions: [[.5, 6.5, null, '电脑、手机同一套表单', null]] })],
      [25, 32.5, sceneFlow],
      [32.5, 37, ctaScene('3 步，表单 + 审批就上线', '不用写代码，业务人员自己就能搭', ['拖字段', '预览', '配审批'])],
    ],
    qr: 32.9, blank: 37,
  },
  '04': {
    file: '04-手机H5移动办公-30s', type: '手机 H5 移动办公', dur: 30,
    scenes: [
      [0, 3, hookScene(['审批、填报、查数', { t: '一部手机全搞定', small: true }], { at: [.1, .8], size: 96 })],
      [3, 9.5, phoneHomeTap({ swap: 3.0, approve: 4.6, items: [[.9, '消息实时推送', '新待办第一时间知道'], [3.2, '手机一键审批', '详情、照片、进度一屏看全'], [4.8, '自动流转', '通过即通知下一步']] })],
      [9.5, 16, phoneFormFill({ captions: [[.4, 6.5, '移动填报', '现场发现，现场登记', null, 1000]] })],
      [16, 22, phoneScene({ x: 760, y: CY + 24, s: .8, tilt: -.03, screen: phDash,
        side: u => bullets(u, [[.6, '数据随身看', '看板手机上同样能看'], [1.6, '实时刷新', '新提交的数据马上汇总'], [2.8, 'AI 帮你解读', '一句话说清重点']], 1130, 380, 130) })],
      [22, 27, ctaScene('掌上办公，随时随地', '电脑上搭好的系统，手机直接能用', ['H5 免安装', '拍照上传', '移动审批'])],
    ],
    qr: 22.4, blank: 27,
  },
  '05': {
    file: '05-审批流程-35s', type: '审批流程', dur: 35,
    caps: { flow: [[.9, 8], '可视化配置', '点一点，审批流就配好了', '审核节点 · 会签或签 · 条件分支 · 抄送'] },
    scenes: [
      [0, 3.5, hookScene([{ t: '审批还在微信群里催？', color: '#ffb0b0' }, '让流程自己跑起来'], { at: [.1, 1.5], size: 92, tint: C.red })],
      [3.5, 11.5, sceneFlow],
      [11.5, 21.5, journeyScene([.6, 10, '自动流转', '每一步谁办、办到哪，一目了然', '按隐患等级自动分流 · 待办推送 · 超时催办', 1000])],
      [21.5, 27.5, phoneHomeTap({ swap: 0, approve: 2.2, items: [[.6, '手机上直接审', '出差在外也不耽误'], [2.4, '一键同意', '自动推给下一个人'], [3.4, '进度实时可见', '提交人随时能查']] })],
      [27.5, 32, ctaScene('审批不再等', '流程配一次，以后自动跑', ['条件分支', '会签或签', '抄送催办'])],
    ],
    qr: 27.9, blank: 32,
  },
  '06': {
    file: '06-数据看板与AI问数-32s', type: '数据看板 / AI 问数', dur: 32,
    caps: { insight: [[2.6, 5.6], 'AI 问数', '用说的查数据', '自动查表、算数、对比，结论和依据一起给', { y: 950, size: 54 }] },
    scenes: [
      [0, 2.5, hookScene([{ t: '报表还靠 Excel 熬夜拼？', color: '#ffc0b0' }], { at: [.1], size: 92, tint: C.red })],
      [2.5, 11.5, dashScene({ captions: [[.8, 6.3, '拖组件', '拖一拖，看板就搭好了', '指标卡 · 柱状图 · 折线图 · 明细表'], [6.5, 9, '自动出数', '表单数据实时汇总，自动刷新', null]] })],
      [11.5, 15.5, insightReal([.5, 4, 'AI 问数', '直接问，不用写公式', null])],
      [15.5, 23.5, seg(scene6, 0, .78)],
      [23.5, 29, ctaScene('数据自己会说话', '看板实时更新，AI 帮你找答案', ['看板', 'AI 问数', '导出报告'])],
    ],
    qr: 23.9, blank: 29,
  },
  '07': {
    file: '07-应用市场与合作伙伴-45s', type: '应用市场与合作伙伴', dur: 45,
    caps: {
      market1: [[.6, 4.4], '应用市场', '拿来即用：系统、模板、AI 小工具', '服务商上架 · 买前看得见结构 · 装前自动预检', { y: 905, size: 58 }],
      market2: [[6.0, 8], null, '组合包，一次装齐', null, { y: 860, size: 56 }],
      partner1: [[1.4, 5.2], '合作伙伴', '找对的服务商，帮你把系统搭好', '名录 · 评分 · 标签 · 平台内对话', { y: 900, size: 58 }],
      partner2: [[5.6, 10], '委托搭建', '委托服务商 · 沙箱交付 · 一键发布', '伙伴用自己的账号进入，全程留痕，生产数据零打扰', { y: 290, size: 56 }],
    },
    scenes: [
      [0, 3, hookScene(['不用从零开始', { t: '现成的系统，拿来即用', small: true }], { at: [.1, .8] })],
      [3, 11, scene9],
      [11, 17, realScene({ title: '工作台', shots: [[0, 'home']], cam: [[0, 960, 600, .95], [1.0, 700, 650, 1.5], [6, 720, 650, 1.55]],
        captions: [[.8, 6, '装好即用', '装完就出现在你的工作台', '表单、审批、打印、看板一起装好']] })],
      [17, 27, scene8],
      [27, 31, beatWords([['找伙伴', C.cyan], ['发委托', C.violet], ['沙箱搭', C.blue], ['一键发', C.gold], ['上市场', C.green], ['组合装', C.pink]], .5, '生态共建，一起把系统做好')],
      [31, 42, ctaScene('找系统、找伙伴，都在这里', '应用市场 + 合作伙伴，开箱即用', ['现成系统', '行业模板', '认证伙伴'], { size: 74 })],
    ],
    qr: 31.4, blank: 42,
  },
  '08': {
    file: '08-行业场景-安全隐患排查-60s', type: '行业场景：工厂安全隐患排查', dur: 60,
    caps: {
      flow: null,
      insight: [[2.6, 6], '⑤ AI 问数', '月底汇报，张口就问', null, { y: 950, size: 54 }],
      ai: [[6.8, 10.6], '这套系统怎么来的？', '一句话，AI 就能生成', null, { y: 860, size: 72 }],
    },
    scenes: [
      [0, 4, hookScene(['一家工厂', '一次隐患排查', { t: '从发现到整改，全程闭环', small: true }], { at: [.1, .8, 1.6], size: 100 })],
      [4, 10, scene2],
      [10, 17, phoneFormFill({ captions: [[.4, 7, '① 现场发现', '巡检员手机拍照登记', null, 1000]], items: [[.8, '扫码就填', '不用装 App'], [1.8, '拍照取证', '照片自动存档'], [3.8, '提交即推送', '负责人马上收到']] })],
      [17, 27, journeyScene([.6, 10, '② 自动流转', '按隐患等级分级审批', '一般 → 安全员复核 · 重大 → 安全总监', 1000])],
      [27, 33.5, loopScene([.4, 6.5, '③ 整改闭环', '发现 → 整改 → 复核 → 关闭', '超期自动提醒，责任到人', 1000])],
      [33.5, 40, dashScene({ t: [.5, 1.9, 3.3], fillAt: 4.5, captions: [[.5, 6.5, '④ 数据看板', '隐患数、整改率实时可见', null]] })],
      [40, 45.5, seg(scene6, .2, 1.1)],
      [45.5, 51.5, seg(aiGen, 2.7, 1.35)],
      [51.5, 57, ctaScene('你的行业场景，也能一句话生成', '安全、设备、质量、行政……拿来就能用', ['隐患排查', '设备巡检', '质量追溯'], { size: 66 })],
    ],
    qr: 51.9, blank: 57,
  },
  '09': {
    file: '09-竖屏短视频-15s-9x16', type: '竖屏短视频（抖音 / 视频号）', dur: 15, vert: true,
    caps: {
      form1: [[1.3, 8.2], null, '拖一拖，表单就搭好了', null, 1500],
      form2: [[8.3, 10], null, '马上就能填', null, 1500],
    },
    scenes: [
      [0, 2.5, hookScene(['一句话', '生成', '一套系统'], { at: [.1, .5, .9], size: 160 })],
      [2.5, 7, seg(scene4, 0, 2.2)],
      [7, 10, phoneScene({ y: 1000, s: 1.45, screen: u => phForm(u, { shoot: .9, submit: 2.1 }), glow: true,
        side: u => txt('手机直接填', CX, 300, { size: 72, weight: 900, u: u - .2, glow: 24, grad: ['#ffffff', '#9ff3ff', '#ffffff'] }) })],
      [10, 12.5, ctaScene('零代码 + AI', '你的业务系统，今天就上线', ['表单', '审批', '看板'])],
    ],
    qr: 10.2, blank: 12.5,
  },
  '10': {
    file: '10-痛点与解决方案对比-25s', type: '客户痛点 → 解决方案对比', dur: 25,
    scenes: [
      [0, 2.5, hookScene([{ t: '以前', color: '#ff9a9a' }, { t: 'VS', small: true }, '现在'], { at: [.1, .5, .8], size: 110, tint: C.red })],
      [2.5, 16.5, compareScene([
        ['paper', '纸质登记，手抄汇总', '手机扫码，现场填报', phoneCard],
        ['chat', '微信群里催审批', '审批自动流转、自动催办', cropCard('flow3', 520, 180, 800, 660, 540)],
        ['excel', 'Excel 熬夜拼报表', '看板实时出数', cropCard('dash3', 600, 230, 920, 630, 700, (pu, cam) => dashFill(pu, cam, 1.5))],
        ['wait', '找外包、排期、反复改', '一句话，AI 生成系统', cropCard('home_typed', 250, 120, 820, 360, 760)],
      ])],
      [16.5, 22, ctaScene('换个方式管业务', '零代码 + AI，让系统跟着业务走', ['更快', '更省心', '人人会用'])],
    ],
    qr: 16.9, blank: 22,
  },
};

// ---------------- 合成 ----------------
const VID = window.VID;
const V = VIDEOS[VID];
window.CAPS = V.caps || {};
window.META = { id: VID, file: V.file, type: V.type, dur: V.dur, w: W, h: H, qr: V.qr, blank: V.blank, slot: SLOT,
  cuts: V.scenes.map(x => x[0]).filter(t => t > 0) };
const DURATION = V.dur;
const CUTS = V.scenes.map(s => s[0]).filter(t => t > 0);
const grainC = document.createElement('canvas'); grainC.width = grainC.height = 256;
{ const g = grainC.getContext('2d'); const id = g.createImageData(256, 256);
  for (let i = 0; i < id.data.length; i += 4) { const v = rnd(i * .37) * 255; id.data[i] = id.data[i + 1] = id.data[i + 2] = v; id.data[i + 3] = 255; }
  g.putImageData(id, 0, 0); }

function renderAt(T) {
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.globalAlpha = 1; ctx.globalCompositeOperation = 'source-over'; ctx.filter = 'none'; ctx.shadowBlur = 0;
  ctx.fillStyle = '#000'; ctx.fillRect(0, 0, W, H);
  const B = V.blank;
  if (T < B) {
    let sx = 0, sy = 0;
    CUTS.forEach(t => { const d = T - t; if (d >= 0 && d < 1) { const a = 7 * Math.exp(-d * 7); sx += Math.sin(d * 90) * a; sy += Math.cos(d * 73) * a; } });
    ctx.save(); ctx.translate(sx, sy);
    for (const [a, b, fn] of V.scenes) {
      if (T >= a && T < b) {
        ctx.save(); fn(T - a); ctx.restore();
        const fin = prog(T, a, a + .25);
        if (fin < 1) { ctx.fillStyle = `rgba(3,5,11,${1 - E.outCubic(fin)})`; ctx.fillRect(-50, -50, W + 100, H + 100); }
      }
    }
    ctx.restore();
    ctx.setTransform(1, 0, 0, 1, 0, 0); ctx.globalAlpha = 1; ctx.filter = 'none'; ctx.shadowBlur = 0;
    let fl = 0;
    CUTS.forEach(t => { const x = T - t; if (x >= 0) fl += .32 * Math.exp(-x * 9); });
    if (fl > .005) { ctx.save(); ctx.globalCompositeOperation = 'lighter'; ctx.fillStyle = `rgba(220,240,255,${clamp(fl)})`; ctx.fillRect(0, 0, W, H); ctx.restore(); }
    const vg = ctx.createRadialGradient(CX, CY, Math.min(W, H) * .4, CX, CY, Math.max(W, H) * .62);
    vg.addColorStop(0, 'rgba(0,0,0,0)'); vg.addColorStop(1, 'rgba(0,0,0,0.55)');
    ctx.fillStyle = vg; ctx.fillRect(0, 0, W, H);
    ctx.save(); ctx.globalAlpha = .05; ctx.globalCompositeOperation = 'overlay';
    const ox = Math.floor(rnd(Math.floor(T * 30)) * 256), oy = Math.floor(rnd(Math.floor(T * 30) + 7) * 256);
    ctx.translate(-ox, -oy); ctx.fillStyle = ctx.createPattern(grainC, 'repeat'); ctx.fillRect(0, 0, W + 256, H + 256); ctx.restore();
    // 二维码位（流入 → 常驻，结尾空白前淡出）
    if (T >= V.qr) qrSlot(T - V.qr, prog(T, B - .6, B - .05));
    // Logo 干净区（全程）
    logoPlate();
    // 进入结尾空白的过渡
    const bp = prog(T, B - .6, B);
    if (bp > 0) { ctx.save(); ctx.globalAlpha = E.inOutSine(bp); blankBg(); ctx.restore(); }
  } else {
    blankBg();
  }
}
window.renderAt = renderAt;
window.DURATION = DURATION;

import type { StickerId } from './schema';

/** 贴纸绘制需要的最小画布接口（浏览器与 @napi-rs/canvas 都支持） */
export interface PathCtx {
  fillStyle: unknown;
  strokeStyle: unknown;
  lineWidth: number;
  lineJoin: string;
  lineCap: string;
  beginPath(): void;
  moveTo(x: number, y: number): void;
  lineTo(x: number, y: number): void;
  bezierCurveTo(a: number, b: number, c: number, d: number, e: number, f: number): void;
  quadraticCurveTo(a: number, b: number, c: number, d: number): void;
  arc(x: number, y: number, r: number, a0: number, a1: number, ccw?: boolean): void;
  closePath(): void;
  fill(): void;
  stroke(): void;
}

export const STICKER_LABEL: Record<StickerId, string> = {
  star: '星星', burst: '爆炸签', heart: '爱心', arrow: '箭头', check: '对勾', bolt: '闪电',
  crown: '皇冠', bubble: '对话框', pin: '定位', play: '播放', ribbon: '飘带', sparkle: '闪光',
};

/** 贴纸文字区域：中心 y 与可用宽度（均以贴纸边长为单位） */
export const STICKER_LABEL_BOX: Record<StickerId, { y: number; w: number; size: number }> = {
  star: { y: 0.04, w: 0.42, size: 0.14 },
  burst: { y: 0, w: 0.66, size: 0.2 },
  heart: { y: -0.02, w: 0.5, size: 0.15 },
  arrow: { y: 0, w: 0.5, size: 0.14 },
  check: { y: 0, w: 0.6, size: 0.18 },
  bolt: { y: 0, w: 0.4, size: 0.14 },
  crown: { y: 0.15, w: 0.7, size: 0.13 },
  bubble: { y: -0.09, w: 0.85, size: 0.2 },
  pin: { y: -0.12, w: 0.4, size: 0.12 },
  play: { y: 0, w: 0.6, size: 0.18 },
  ribbon: { y: 0, w: 0.7, size: 0.18 },
  sparkle: { y: 0, w: 0.4, size: 0.12 },
};

function poly(ctx: PathCtx, pts: [number, number][], s: number) {
  ctx.beginPath();
  pts.forEach(([x, y], i) => (i ? ctx.lineTo(x * s, y * s) : ctx.moveTo(x * s, y * s)));
  ctx.closePath();
}

function starPts(n: number, outer: number, inner: number, rot = -Math.PI / 2): [number, number][] {
  const pts: [number, number][] = [];
  for (let i = 0; i < n * 2; i++) {
    const r = i % 2 ? inner : outer;
    const a = rot + (i * Math.PI) / n;
    pts.push([Math.cos(a) * r, Math.sin(a) * r]);
  }
  return pts;
}

function circle(ctx: PathCtx, x: number, y: number, r: number) {
  ctx.beginPath();
  ctx.arc(x, y, r, 0, Math.PI * 2);
  ctx.closePath();
}

/** 以原点为中心、边长 s 的正方形内绘制贴纸 */
export function drawSticker(ctx: PathCtx, id: StickerId, s: number, c1: string, c2: string) {
  ctx.lineJoin = 'round';
  ctx.lineCap = 'round';
  switch (id) {
    case 'star':
      poly(ctx, starPts(5, 0.5, 0.21), s);
      ctx.fillStyle = c1;
      ctx.fill();
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.03;
      ctx.stroke();
      break;
    case 'burst':
      poly(ctx, starPts(16, 0.5, 0.41), s);
      ctx.fillStyle = c1;
      ctx.fill();
      poly(ctx, starPts(16, 0.43, 0.36), s);
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.015;
      ctx.stroke();
      break;
    case 'heart':
      ctx.beginPath();
      ctx.moveTo(0, 0.42 * s);
      ctx.bezierCurveTo(-0.56 * s, 0.05 * s, -0.4 * s, -0.48 * s, 0, -0.17 * s);
      ctx.bezierCurveTo(0.4 * s, -0.48 * s, 0.56 * s, 0.05 * s, 0, 0.42 * s);
      ctx.closePath();
      ctx.fillStyle = c1;
      ctx.fill();
      ctx.beginPath();
      ctx.moveTo(-0.3 * s, -0.16 * s);
      ctx.quadraticCurveTo(-0.27 * s, -0.27 * s, -0.16 * s, -0.27 * s);
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.04;
      ctx.stroke();
      break;
    case 'arrow':
      poly(ctx, [[-0.5, -0.13], [0.08, -0.13], [0.08, -0.32], [0.5, 0], [0.08, 0.32], [0.08, 0.13], [-0.5, 0.13]], s);
      ctx.fillStyle = c1;
      ctx.fill();
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.025;
      ctx.stroke();
      break;
    case 'check':
      circle(ctx, 0, 0, 0.48 * s);
      ctx.fillStyle = c1;
      ctx.fill();
      ctx.beginPath();
      ctx.moveTo(-0.22 * s, 0.02 * s);
      ctx.lineTo(-0.06 * s, 0.18 * s);
      ctx.lineTo(0.24 * s, -0.16 * s);
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.1;
      ctx.stroke();
      break;
    case 'bolt':
      poly(ctx, [[0.1, -0.5], [-0.3, 0.07], [-0.03, 0.07], [-0.12, 0.5], [0.3, -0.09], [0.03, -0.09]], s);
      ctx.fillStyle = c1;
      ctx.fill();
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.03;
      ctx.stroke();
      break;
    case 'crown':
      poly(ctx, [[-0.45, 0.32], [-0.45, -0.18], [-0.22, 0.04], [0, -0.3], [0.22, 0.04], [0.45, -0.18], [0.45, 0.32]], s);
      ctx.fillStyle = c1;
      ctx.fill();
      for (const [x, y] of [[-0.45, -0.22], [0, -0.34], [0.45, -0.22]] as const) {
        circle(ctx, x * s, y * s, 0.06 * s);
        ctx.fillStyle = c2;
        ctx.fill();
      }
      break;
    case 'bubble': {
      const r = 0.15 * s;
      const x = -0.5 * s;
      const y = -0.4 * s;
      const w = s;
      const h = 0.62 * s;
      ctx.beginPath();
      ctx.moveTo(x + r, y);
      ctx.lineTo(x + w - r, y);
      ctx.quadraticCurveTo(x + w, y, x + w, y + r);
      ctx.lineTo(x + w, y + h - r);
      ctx.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
      ctx.lineTo(-0.05 * s, y + h);
      ctx.lineTo(-0.32 * s, 0.45 * s);
      ctx.lineTo(-0.25 * s, y + h);
      ctx.lineTo(x + r, y + h);
      ctx.quadraticCurveTo(x, y + h, x, y + h - r);
      ctx.lineTo(x, y + r);
      ctx.quadraticCurveTo(x, y, x + r, y);
      ctx.closePath();
      ctx.fillStyle = c1;
      ctx.fill();
      ctx.strokeStyle = c2;
      ctx.lineWidth = s * 0.02;
      ctx.stroke();
      break;
    }
    case 'pin':
      ctx.beginPath();
      ctx.moveTo(0, 0.5 * s);
      ctx.bezierCurveTo(-0.1 * s, 0.3 * s, -0.33 * s, 0.12 * s, -0.33 * s, -0.12 * s);
      ctx.arc(0, -0.12 * s, 0.33 * s, Math.PI, Math.PI * 2);
      ctx.bezierCurveTo(0.33 * s, 0.12 * s, 0.1 * s, 0.3 * s, 0, 0.5 * s);
      ctx.closePath();
      ctx.fillStyle = c1;
      ctx.fill();
      circle(ctx, 0, -0.12 * s, 0.13 * s);
      ctx.fillStyle = c2;
      ctx.fill();
      break;
    case 'play':
      circle(ctx, 0, 0, 0.48 * s);
      ctx.fillStyle = c1;
      ctx.fill();
      poly(ctx, [[-0.12, -0.2], [0.22, 0], [-0.12, 0.2]], s);
      ctx.fillStyle = c2;
      ctx.fill();
      break;
    case 'ribbon':
      ctx.fillStyle = c2;
      poly(ctx, [[-0.5, -0.08], [-0.3, -0.08], [-0.3, 0.26], [-0.5, 0.26], [-0.42, 0.09]], s);
      ctx.fill();
      poly(ctx, [[0.5, -0.08], [0.3, -0.08], [0.3, 0.26], [0.5, 0.26], [0.42, 0.09]], s);
      ctx.fill();
      poly(ctx, [[-0.4, -0.18], [0.4, -0.18], [0.4, 0.16], [-0.4, 0.16]], s);
      ctx.fillStyle = c1;
      ctx.fill();
      break;
    case 'sparkle': {
      const sp = (cx: number, cy: number, k: number) => {
        ctx.beginPath();
        ctx.moveTo(cx * s, (cy - 0.5 * k) * s);
        ctx.quadraticCurveTo((cx + 0.06 * k) * s, (cy - 0.06 * k) * s, (cx + 0.5 * k) * s, cy * s);
        ctx.quadraticCurveTo((cx + 0.06 * k) * s, (cy + 0.06 * k) * s, cx * s, (cy + 0.5 * k) * s);
        ctx.quadraticCurveTo((cx - 0.06 * k) * s, (cy + 0.06 * k) * s, (cx - 0.5 * k) * s, cy * s);
        ctx.quadraticCurveTo((cx - 0.06 * k) * s, (cy - 0.06 * k) * s, cx * s, (cy - 0.5 * k) * s);
        ctx.closePath();
      };
      sp(-0.06, 0.06, 0.86);
      ctx.fillStyle = c1;
      ctx.fill();
      sp(0.32, -0.32, 0.3);
      ctx.fillStyle = c2;
      ctx.fill();
      break;
    }
  }
}

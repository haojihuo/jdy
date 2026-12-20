import { drawFrame, mosaicRegions, type Ctx2D, type FrameInfo, type Scene, type SceneImage, type TemplateDoc } from '@zhenyin/engine';
import { useEffect, useRef, useState, type MutableRefObject } from 'react';
import type { Clock } from './clock';
import { canvasSize, clamp, updateLayer } from './model';

interface Props {
  doc: TemplateDoc;
  docRef: MutableRefObject<TemplateDoc | null>;
  clock: Clock;
  videoRef: MutableRefObject<HTMLVideoElement | null>;
  hasVideo: boolean;
  valuesRef: MutableRefObject<Record<string, string>>;
  imagesRef: MutableRefObject<Record<string, SceneImage | undefined>>;
  selected: string | null;
  onSelect: (id: string | null) => void;
  commit: (f: (d: TemplateDoc) => TemplateDoc, key?: string) => void;
  safeArea: boolean;
  readOnly: boolean;
}

interface Drag {
  mode: 'move' | 'resize' | 'resize-h';
  id: string;
  px: number;
  py: number;
  x: number;
  y: number;
  w: number;
  h: number;
}

function hasHeight(doc: TemplateDoc | null, id: string | null): boolean {
  const l = id ? doc?.layers.find((x) => x.id === id) : undefined;
  return !!l && (l.type === 'shape' || l.type === 'mosaic');
}

let mosaicTmp: HTMLCanvasElement | null = null;
const tmpCanvas = (w: number, h: number) => {
  if (!mosaicTmp) mosaicTmp = document.createElement('canvas');
  mosaicTmp.width = Math.max(1, Math.ceil(w));
  mosaicTmp.height = Math.max(1, Math.ceil(h));
  return mosaicTmp;
};

/**
 * 预览打码：模糊按区域内像素做高斯模糊（边缘像素外延，与 FFmpeg 先裁切再 gblur 一致）；
 * 马赛克按块缩小再放大。
 */
function applyMosaics(ctx: CanvasRenderingContext2D, scene: Scene, t: number) {
  const src = ctx.canvas;
  for (const m of mosaicRegions(scene)) {
    if (t < m.start || t >= m.end) continue;
    const { x, y, w, h } = m;
    if (m.mode === 'pixelate') {
      const sw = Math.ceil(w / m.block);
      const sh = Math.ceil(h / m.block);
      const tmp = tmpCanvas(sw, sh);
      const g = tmp.getContext('2d')!;
      g.imageSmoothingEnabled = true;
      g.imageSmoothingQuality = 'high';
      g.drawImage(src, x, y, sw * m.block, sh * m.block, 0, 0, sw, sh);
      ctx.save();
      ctx.beginPath();
      ctx.rect(x, y, w, h);
      ctx.clip();
      ctx.imageSmoothingEnabled = false;
      ctx.drawImage(tmp, 0, 0, sw, sh, x, y, sw * m.block, sh * m.block);
      ctx.restore();
    } else {
      const pad = Math.ceil(m.sigma * 3);
      const tmp = tmpCanvas(w + pad * 2, h + pad * 2);
      const g = tmp.getContext('2d')!;
      g.clearRect(0, 0, tmp.width, tmp.height);
      g.drawImage(src, x, y, w, h, pad, pad, w, h);
      g.drawImage(src, x, y, w, 1, pad, 0, w, pad);
      g.drawImage(src, x, y + h - 1, w, 1, pad, pad + h, w, pad);
      g.drawImage(src, x, y, 1, h, 0, pad, pad, h);
      g.drawImage(src, x + w - 1, y, 1, h, pad + w, pad, pad, h);
      g.drawImage(src, x, y, 1, 1, 0, 0, pad, pad);
      g.drawImage(src, x + w - 1, y, 1, 1, pad + w, 0, pad, pad);
      g.drawImage(src, x, y + h - 1, 1, 1, 0, pad + h, pad, pad);
      g.drawImage(src, x + w - 1, y + h - 1, 1, 1, pad + w, pad + h, pad, pad);
      ctx.save();
      ctx.beginPath();
      ctx.rect(x, y, w, h);
      ctx.clip();
      ctx.filter = `blur(${m.sigma.toFixed(2)}px)`;
      ctx.drawImage(tmp, x - pad, y - pad);
      ctx.restore();
    }
  }
}

export function Stage(p: Props) {
  const { w: W, h: H } = canvasSize(p.doc.canvas.aspect);
  const wrapRef = useRef<HTMLDivElement>(null);
  const canvasRef = useRef<HTMLCanvasElement>(null);
  const infoRef = useRef<FrameInfo>({ boxes: {}, layouts: {} });
  const dragRef = useRef<Drag | null>(null);
  const guideRef = useRef<{ v: boolean; h: boolean }>({ v: false, h: false });
  const selRef = useRef(p.selected);
  selRef.current = p.selected;
  const [disp, setDisp] = useState({ w: 640, h: 360 });
  const [cursor, setCursor] = useState('default');

  // 画布按比例适配容器
  useEffect(() => {
    const el = wrapRef.current!;
    const ro = new ResizeObserver(() => {
      const r = el.getBoundingClientRect();
      const aw = Math.max(100, r.width - 24);
      const ah = Math.max(100, r.height - 24);
      const s = Math.min(aw / W, ah / H);
      setDisp({ w: Math.floor(W * s), h: Math.floor(H * s) });
    });
    ro.observe(el);
    return () => ro.disconnect();
  }, [W, H]);

  // 绘制循环：底片帧 + 引擎画叠加层（与服务端同一段代码）
  useEffect(() => {
    const cv = canvasRef.current!;
    const ctx = cv.getContext('2d')!;
    let raf = 0;
    let last = performance.now();
    const loop = (now: number) => {
      const doc = p.docRef.current;
      if (doc) {
        const D = doc.canvas.ref_duration;
        const v = p.videoRef.current;
        if (p.clock.playing) {
          // 视频可解码时跟随视频时间；不可解码或无视频时用本地时钟推进
          if (p.hasVideo && v && v.readyState >= 2 && !v.error) p.clock.set(Math.min(v.currentTime, D));
          else p.clock.set((p.clock.t + (now - last) / 1000) % D);
        }
        const t = p.clock.t;
        ctx.clearRect(0, 0, W, H);
        if (p.hasVideo && v && v.readyState >= 2 && !v.error) drawVideo(ctx, v, W, H, doc.canvas.aspect_policy);
        else drawPlaceholder(ctx, W, H, p.hasVideo);
        const scene: Scene = { doc, values: p.valuesRef.current, images: p.imagesRef.current, width: W, height: H, duration: D };
        // 打码作用在底片上（叠加层之下），与出片时 FFmpeg 的处理顺序一致
        applyMosaics(ctx, scene, t);
        infoRef.current = drawFrame(ctx, scene, t, { placeholder: true });
        if (p.safeArea) {
          ctx.save();
          ctx.setLineDash([8, 8]);
          ctx.strokeStyle = 'rgba(255,255,255,0.35)';
          ctx.lineWidth = 2;
          ctx.strokeRect(W * 0.05, H * 0.05, W * 0.9, H * 0.9);
          ctx.restore();
        }
        const g = guideRef.current;
        if (dragRef.current && (g.v || g.h)) {
          ctx.save();
          ctx.strokeStyle = '#ff4fd8';
          ctx.lineWidth = 2;
          if (g.v) {
            ctx.beginPath();
            ctx.moveTo(W / 2, 0);
            ctx.lineTo(W / 2, H);
            ctx.stroke();
          }
          if (g.h) {
            ctx.beginPath();
            ctx.moveTo(0, H / 2);
            ctx.lineTo(W, H / 2);
            ctx.stroke();
          }
          ctx.restore();
        }
        const b = selRef.current ? infoRef.current.boxes[selRef.current] : undefined;
        if (b) {
          ctx.save();
          ctx.strokeStyle = '#5d86ff';
          ctx.lineWidth = 3;
          ctx.strokeRect(b.x - 5, b.y - 5, b.w + 10, b.h + 10);
          ctx.fillStyle = '#5d86ff';
          ctx.fillRect(b.x + b.w + 5 - 7, b.y + b.h / 2 - 12, 14, 24);
          if (hasHeight(doc, selRef.current)) ctx.fillRect(b.x + b.w / 2 - 12, b.y + b.h + 5 - 7, 24, 14);
          ctx.restore();
        }
      }
      last = now;
      raf = requestAnimationFrame(loop);
    };
    raf = requestAnimationFrame(loop);
    return () => cancelAnimationFrame(raf);
  }, [W, H, p.hasVideo, p.safeArea]);

  const toCanvas = (e: React.PointerEvent) => {
    const r = canvasRef.current!.getBoundingClientRect();
    return { x: ((e.clientX - r.left) / r.width) * W, y: ((e.clientY - r.top) / r.height) * H };
  };
  const scaleK = W / disp.w;

  /** 'w' 右侧手柄改宽度，'h' 底部手柄改高度（形状、打码） */
  const hitHandle = (x: number, y: number): 'w' | 'h' | null => {
    const b = selRef.current ? infoRef.current.boxes[selRef.current] : undefined;
    if (!b) return null;
    if (Math.abs(x - (b.x + b.w + 5)) < 12 * scaleK && Math.abs(y - (b.y + b.h / 2)) < 18 * scaleK) return 'w';
    if (hasHeight(p.docRef.current, selRef.current) && Math.abs(x - (b.x + b.w / 2)) < 18 * scaleK && Math.abs(y - (b.y + b.h + 5)) < 12 * scaleK) return 'h';
    return null;
  };
  const hitLayer = (x: number, y: number) => {
    const doc = p.docRef.current!;
    for (let i = doc.layers.length - 1; i >= 0; i--) {
      const b = infoRef.current.boxes[doc.layers[i].id];
      if (b && x >= b.x - 6 && x <= b.x + b.w + 6 && y >= b.y - 6 && y <= b.y + b.h + 6) return doc.layers[i].id;
    }
    return null;
  };

  const onDown = (e: React.PointerEvent) => {
    const pt = toCanvas(e);
    const doc = p.docRef.current!;
    const handle = p.readOnly ? null : hitHandle(pt.x, pt.y);
    if (handle) {
      const l = doc.layers.find((x) => x.id === selRef.current)!;
      dragRef.current = { mode: handle === 'w' ? 'resize' : 'resize-h', id: l.id, px: pt.x, py: pt.y, x: l.x, y: l.y, w: l.w, h: 'h' in l ? l.h : 0 };
    } else {
      const id = hitLayer(pt.x, pt.y);
      p.onSelect(id);
      if (!id || p.readOnly) return;
      const l = doc.layers.find((x) => x.id === id)!;
      dragRef.current = { mode: 'move', id, px: pt.x, py: pt.y, x: l.x, y: l.y, w: l.w, h: 'h' in l ? l.h : 0 };
    }
    (e.target as HTMLElement).setPointerCapture(e.pointerId);
  };
  const onMove = (e: React.PointerEvent) => {
    const pt = toCanvas(e);
    const d = dragRef.current;
    if (!d) {
      const h = p.readOnly ? null : hitHandle(pt.x, pt.y);
      setCursor(h === 'w' ? 'ew-resize' : h === 'h' ? 'ns-resize' : hitLayer(pt.x, pt.y) ? 'move' : 'default');
      return;
    }
    if (d.mode === 'resize-h') {
      const nh = clamp(d.h + (2 * (pt.y - d.py)) / H, 0.01, 1);
      p.commit((doc) => updateLayer(doc, d.id, (l) => ('h' in l ? { ...l, h: Math.round(nh * 10000) / 10000 } : l)), `resize-h:${d.id}`);
      return;
    }
    if (d.mode === 'move') {
      let nx = clamp(d.x + (pt.x - d.px) / W, 0, 1);
      let ny = clamp(d.y + (pt.y - d.py) / H, 0, 1);
      const g = { v: false, h: false };
      if (!e.altKey && Math.abs(nx - 0.5) < 0.012) {
        nx = 0.5;
        g.v = true;
      }
      if (!e.altKey && Math.abs(ny - 0.5) < 0.012) {
        ny = 0.5;
        g.h = true;
      }
      guideRef.current = g;
      p.commit((doc) => updateLayer(doc, d.id, (l) => ({ ...l, x: Math.round(nx * 10000) / 10000, y: Math.round(ny * 10000) / 10000 })), `drag:${d.id}`);
    } else {
      const nw = clamp(d.w + (2 * (pt.x - d.px)) / W, 0.02, 1);
      p.commit((doc) => updateLayer(doc, d.id, (l) => ({ ...l, w: Math.round(nw * 10000) / 10000 })), `resize:${d.id}`);
    }
  };
  const onUp = () => {
    dragRef.current = null;
    guideRef.current = { v: false, h: false };
  };

  return (
    <div className="stage-wrap" ref={wrapRef}>
      <canvas
        ref={canvasRef}
        width={W}
        height={H}
        style={{ width: disp.w, height: disp.h, cursor }}
        className="stage-canvas"
        data-testid="stage-canvas"
        onPointerDown={onDown}
        onPointerMove={onMove}
        onPointerUp={onUp}
        onPointerCancel={onUp}
        onDoubleClick={() => document.getElementById('insp-text')?.focus()}
      />
    </div>
  );
}

function drawVideo(ctx: CanvasRenderingContext2D, v: HTMLVideoElement, W: number, H: number, policy: string) {
  const vw = v.videoWidth || W;
  const vh = v.videoHeight || H;
  const s = policy === 'pad' ? Math.min(W / vw, H / vh) : Math.max(W / vw, H / vh);
  const dw = vw * s;
  const dh = vh * s;
  ctx.fillStyle = '#000';
  ctx.fillRect(0, 0, W, H);
  ctx.drawImage(v, (W - dw) / 2, (H - dh) / 2, dw, dh);
}

function drawPlaceholder(ctx: CanvasRenderingContext2D, W: number, H: number, loading: boolean) {
  const g = ctx.createLinearGradient(0, 0, W, H);
  g.addColorStop(0, '#20263a');
  g.addColorStop(1, '#141820');
  ctx.fillStyle = g;
  ctx.fillRect(0, 0, W, H);
  ctx.strokeStyle = 'rgba(255,255,255,0.05)';
  ctx.lineWidth = 1;
  for (let x = 0; x < W; x += 40) {
    ctx.beginPath();
    ctx.moveTo(x, 0);
    ctx.lineTo(x, H);
    ctx.stroke();
  }
  for (let y = 0; y < H; y += 40) {
    ctx.beginPath();
    ctx.moveTo(0, y);
    ctx.lineTo(W, y);
    ctx.stroke();
  }
  ctx.fillStyle = 'rgba(255,255,255,0.35)';
  ctx.font = `500 ${Math.round(H * 0.035)}px system-ui, sans-serif`;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'middle';
  ctx.fillText(loading ? '示例视频加载中…' : '上传示例视频后在这里预览（顶栏「示例视频」）', W / 2, H * 0.12);
}

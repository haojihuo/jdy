/**
 * 打印模板本地图片压缩（插入图 / 对照底图）。
 * 仅做客户端缩放与质量压缩，不上传。
 */

export interface CompressImageOptions {
  /** 长边上限，默认 1200 */
  maxEdge?: number;
  /** JPEG 质量 0–1，默认 0.78 */
  jpegQuality?: number;
  /** 压缩后 dataURL 体积上限（字节），超出则继续降质量；默认 800KB */
  maxBytes?: number;
  /** 强制输出 MIME；默认按是否需要透明：无透明用 jpeg */
  mime?: 'image/jpeg' | 'image/png';
}

const DEFAULT_MAX_EDGE = 1200;
const DEFAULT_JPEG_QUALITY = 0.78;
const DEFAULT_MAX_BYTES = 800 * 1024;
const QUALITY_STEPS = [0.78, 0.7, 0.62, 0.55, 0.48, 0.42];

function loadImageFromUrl(url: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = () => reject(new Error('图片加载失败'));
    img.src = url;
  });
}

function readFileAsDataUrl(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result || ''));
    reader.onerror = () => reject(new Error('文件读取失败'));
    reader.readAsDataURL(file);
  });
}

function drawScaled(
  img: CanvasImageSource,
  naturalWidth: number,
  naturalHeight: number,
  maxEdge: number,
): HTMLCanvasElement {
  let w = naturalWidth;
  let h = naturalHeight;
  if (w > maxEdge || h > maxEdge) {
    const ratio = Math.min(maxEdge / w, maxEdge / h);
    w = Math.max(1, Math.round(w * ratio));
    h = Math.max(1, Math.round(h * ratio));
  }
  const canvas = document.createElement('canvas');
  canvas.width = w;
  canvas.height = h;
  const ctx = canvas.getContext('2d');
  if (!ctx) throw new Error('无法创建画布');
  ctx.drawImage(img, 0, 0, w, h);
  return canvas;
}

function canvasToDataUrlWithinBudget(
  canvas: HTMLCanvasElement,
  mime: 'image/jpeg' | 'image/png',
  maxBytes: number,
  startQuality: number,
): string {
  if (mime === 'image/png') {
    return canvas.toDataURL('image/png');
  }
  const qualities = [startQuality, ...QUALITY_STEPS.filter((q) => q < startQuality - 0.01)];
  let best = canvas.toDataURL('image/jpeg', qualities[0] ?? DEFAULT_JPEG_QUALITY);
  for (const q of qualities) {
    const next = canvas.toDataURL('image/jpeg', q);
    best = next;
    // dataURL 约比二进制大约 4/3，用长度粗估
    if ((next.length * 3) / 4 <= maxBytes) return next;
  }
  return best;
}

/** 从 File 压缩为 dataURL */
export async function compressImageFile(
  file: File,
  options: CompressImageOptions = {},
): Promise<string> {
  const dataUrl = await readFileAsDataUrl(file);
  return compressImageDataUrl(dataUrl, {
    ...options,
    mime: options.mime ?? (file.type === 'image/png' ? 'image/png' : 'image/jpeg'),
  });
}

/** 从已有 dataURL / blob URL 压缩 */
export async function compressImageDataUrl(
  sourceUrl: string,
  options: CompressImageOptions = {},
): Promise<string> {
  const maxEdge = options.maxEdge ?? DEFAULT_MAX_EDGE;
  const jpegQuality = options.jpegQuality ?? DEFAULT_JPEG_QUALITY;
  const maxBytes = options.maxBytes ?? DEFAULT_MAX_BYTES;
  const mime = options.mime ?? 'image/jpeg';

  const img = await loadImageFromUrl(sourceUrl);
  const canvas = drawScaled(img, img.naturalWidth, img.naturalHeight, maxEdge);
  return canvasToDataUrlWithinBudget(canvas, mime, maxBytes, jpegQuality);
}

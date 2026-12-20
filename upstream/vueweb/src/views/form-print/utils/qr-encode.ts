import QRCode from 'qrcode';

const cache = new Map<string, string>();

/** 把文本编成可扫描的二维码 data URL（真码，不是外观占位） */
export async function encodeQrDataUrl(text: string, size = 120): Promise<string> {
  const payload = String(text ?? '').trim();
  if (!payload) {
    throw new Error('二维码内容为空');
  }
  const width = Math.max(64, Math.round(size));
  const key = `${width}\0${payload}`;
  const hit = cache.get(key);
  if (hit) return hit;
  const url = await QRCode.toDataURL(payload, {
    width,
    margin: 1,
    errorCorrectionLevel: 'M',
  });
  cache.set(key, url);
  return url;
}

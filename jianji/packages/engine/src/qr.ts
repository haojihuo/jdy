import qrcode from 'qrcode-generator';

// 中文等非 ASCII 内容按 UTF-8 编码（主流扫码器都按 UTF-8 解析）
qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];

export interface QrMatrix {
  size: number;
  dark: Uint8Array;
}

const cache = new Map<string, QrMatrix | null>();

/** 编码二维码矩阵；内容超出容量返回 null。结果按内容缓存（每帧都会调用） */
export function qrMatrix(text: string, ecl: 'L' | 'M' | 'Q' | 'H'): QrMatrix | null {
  const k = `${ecl}\u0000${text}`;
  const hit = cache.get(k);
  if (hit !== undefined) return hit;
  let out: QrMatrix | null = null;
  if (text) {
    try {
      const qr = qrcode(0, ecl);
      qr.addData(text, 'Byte');
      qr.make();
      const n = qr.getModuleCount();
      const dark = new Uint8Array(n * n);
      for (let r = 0; r < n; r++) for (let c = 0; c < n; c++) dark[r * n + c] = qr.isDark(r, c) ? 1 : 0;
      out = { size: n, dark };
    } catch {
      out = null;
    }
  }
  if (cache.size > 256) cache.clear();
  cache.set(k, out);
  return out;
}

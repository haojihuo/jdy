import fs from 'node:fs';

export interface ImageHeader {
  format: 'png' | 'jpeg' | 'webp';
  mime: string;
  width: number;
  height: number;
}

/** 只读文件头判断真实格式和尺寸，不解码像素（防图片炸弹） */
export function sniffImage(b: Buffer): ImageHeader | null {
  if (b.length >= 24 && b.readUInt32BE(0) === 0x89504e47 && b.readUInt32BE(4) === 0x0d0a1a0a && b.toString('ascii', 12, 16) === 'IHDR') {
    return { format: 'png', mime: 'image/png', width: b.readUInt32BE(16), height: b.readUInt32BE(20) };
  }
  if (b.length >= 4 && b[0] === 0xff && b[1] === 0xd8) {
    let i = 2;
    while (i + 9 < b.length) {
      if (b[i] !== 0xff) {
        i++;
        continue;
      }
      const m = b[i + 1];
      if (m === 0xff) {
        i++;
        continue;
      }
      if ((m >= 0xc0 && m <= 0xc3) || (m >= 0xc5 && m <= 0xc7) || (m >= 0xc9 && m <= 0xcb) || (m >= 0xcd && m <= 0xcf)) {
        return { format: 'jpeg', mime: 'image/jpeg', height: b.readUInt16BE(i + 5), width: b.readUInt16BE(i + 7) };
      }
      if (m === 0xd8 || m === 0x01 || (m >= 0xd0 && m <= 0xd7)) {
        i += 2;
        continue;
      }
      if (m === 0xd9 || m === 0xda) return null;
      i += 2 + b.readUInt16BE(i + 2);
    }
    return null;
  }
  if (b.length >= 30 && b.toString('ascii', 0, 4) === 'RIFF' && b.toString('ascii', 8, 12) === 'WEBP') {
    const chunk = b.toString('ascii', 12, 16);
    if (chunk === 'VP8 ') return { format: 'webp', mime: 'image/webp', width: b.readUInt16LE(26) & 0x3fff, height: b.readUInt16LE(28) & 0x3fff };
    if (chunk === 'VP8L') {
      const v = b.readUInt32LE(21);
      return { format: 'webp', mime: 'image/webp', width: (v & 0x3fff) + 1, height: ((v >> 14) & 0x3fff) + 1 };
    }
    if (chunk === 'VP8X') return { format: 'webp', mime: 'image/webp', width: 1 + b.readUIntLE(24, 3), height: 1 + b.readUIntLE(27, 3) };
  }
  return null;
}

/** 视频容器魔数：MP4/MOV（ftyp）或 WebM/MKV（EBML）。HLS 播放列表、concat 脚本等文本格式一律拒绝 */
export function sniffVideo(b: Buffer): { container: 'mp4' | 'webm'; mime: string } | null {
  if (b.length >= 12 && b.toString('ascii', 4, 8) === 'ftyp') return { container: 'mp4', mime: 'video/mp4' };
  if (b.length >= 4 && b.readUInt32BE(0) === 0x1a45dfa3) return { container: 'webm', mime: 'video/webm' };
  return null;
}

/**
 * 音频魔数：WAV / MP3 / AAC(ADTS) / OGG / FLAC。M4A 与 MP4 同为 ftyp 容器，由 ffprobe 判断有无画面。
 * 文本类（播放列表、concat 脚本）一律不认。
 */
export function sniffAudio(b: Buffer): { format: 'wav' | 'mp3' | 'aac' | 'ogg' | 'flac' | 'm4a'; mime: string } | null {
  if (b.length >= 12 && b.toString('ascii', 0, 4) === 'RIFF' && b.toString('ascii', 8, 12) === 'WAVE') return { format: 'wav', mime: 'audio/wav' };
  if (b.length >= 4 && b.toString('ascii', 0, 4) === 'OggS') return { format: 'ogg', mime: 'audio/ogg' };
  if (b.length >= 4 && b.toString('ascii', 0, 4) === 'fLaC') return { format: 'flac', mime: 'audio/flac' };
  if (b.length >= 10 && b.toString('ascii', 0, 3) === 'ID3') return { format: 'mp3', mime: 'audio/mpeg' };
  if (b.length >= 4 && b[0] === 0xff && (b[1] & 0xe0) === 0xe0) {
    // ADTS（AAC）：同步字后 layer 位为 00；MPEG 音频 layer 位非 00
    if ((b[1] & 0x06) === 0) return { format: 'aac', mime: 'audio/aac' };
    if ((b[1] & 0x18) !== 0x08 && (b[2] & 0xf0) !== 0xf0) return { format: 'mp3', mime: 'audio/mpeg' };
  }
  if (b.length >= 12 && b.toString('ascii', 4, 8) === 'ftyp') return { format: 'm4a', mime: 'audio/mp4' };
  return null;
}

export function readHead(file: string, n = 65536): Buffer {
  const fd = fs.openSync(file, 'r');
  try {
    const buf = Buffer.alloc(n);
    const read = fs.readSync(fd, buf, 0, n, 0);
    return buf.subarray(0, read);
  } finally {
    fs.closeSync(fd);
  }
}

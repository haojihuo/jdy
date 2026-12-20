import { spawn } from 'node:child_process';
import { config } from '../config';
import { readHead, sniffAudio, sniffVideo } from './sniff';

export interface AudioInfo {
  format: string;
  mime: string;
  duration: number;
  channels: number;
  sampleRate: number;
  codec: string;
}

const AUDIO_FORMATS = /^(wav|mp3|aac|ogg|flac|mov,mp4,m4a,3gp,3g2,mj2)$/;

/** 音频：魔数 + ffprobe；只接受常见容器，必须有音轨，时长有上限 */
export async function probeAudio(file: string): Promise<AudioInfo> {
  const sniff = sniffAudio(readHead(file, 64));
  if (!sniff) throw new MediaError('unsupported_audio', '只支持 MP3 / WAV / M4A / AAC / OGG / FLAC 音频');
  const r = await run('ffprobe', ['-v', 'error', '-protocol_whitelist', 'file', '-print_format', 'json', '-show_format', '-show_streams', file], 30_000);
  if (r.code !== 0) throw new MediaError('invalid_audio', '音频文件无法解析');
  let j: any;
  try {
    j = JSON.parse(r.stdout);
  } catch {
    throw new MediaError('invalid_audio', '音频文件无法解析');
  }
  const fmt = String(j.format?.format_name ?? '');
  if (!AUDIO_FORMATS.test(fmt)) throw new MediaError('unsupported_audio', `不支持的音频格式 ${fmt}`);
  const streams: any[] = j.streams ?? [];
  if (streams.some((s) => s.codec_type === 'video' && s.disposition?.attached_pic !== 1)) throw new MediaError('unsupported_audio', '这是视频文件，不是音频');
  const a = streams.find((s) => s.codec_type === 'audio');
  if (!a) throw new MediaError('invalid_audio', '文件里没有音轨');
  const duration = Number(j.format?.duration ?? a.duration);
  if (!Number.isFinite(duration) || duration <= 0) throw new MediaError('invalid_audio', '无法读取音频时长');
  if (duration > config.maxAudioSeconds) throw new MediaError('audio_too_long', `音频时长 ${duration.toFixed(1)} 秒，超过上限 ${config.maxAudioSeconds} 秒`);
  return { format: sniff.format, mime: sniff.mime, duration, channels: Number(a.channels) || 0, sampleRate: Number(a.sample_rate) || 0, codec: String(a.codec_name ?? '') };
}

export interface VideoInfo {
  container: 'mp4' | 'webm';
  /** 已考虑旋转元数据后的显示尺寸 */
  width: number;
  height: number;
  rotation: number;
  fps: number;
  duration: number;
  hasAudio: boolean;
  hdr: boolean;
  videoCodec: string;
}

export class MediaError extends Error {
  constructor(public code: string, message: string) {
    super(message);
  }
}

export function run(cmd: string, args: string[], timeoutMs: number): Promise<{ code: number; stdout: string; stderr: string }> {
  return new Promise((resolve, reject) => {
    const p = spawn(cmd, args, { stdio: ['ignore', 'pipe', 'pipe'] });
    let stdout = '';
    let stderr = '';
    p.stdout.on('data', (d) => (stdout += d));
    p.stderr.on('data', (d) => {
      if (stderr.length < 20000) stderr += d;
    });
    const timer = setTimeout(() => p.kill('SIGKILL'), timeoutMs);
    p.on('error', (e) => {
      clearTimeout(timer);
      reject(e);
    });
    p.on('close', (code) => {
      clearTimeout(timer);
      resolve({ code: code ?? -1, stdout, stderr });
    });
  });
}

function parseRate(r: string | undefined): number {
  if (!r) return NaN;
  const [a, b] = r.split('/').map(Number);
  return b ? a / b : a;
}

/** 先看魔数，再用 ffprobe（只允许读本地文件）探测；不符合约束直接拒绝 */
export async function probeVideo(file: string): Promise<VideoInfo> {
  const sniff = sniffVideo(readHead(file, 64));
  if (!sniff) throw new MediaError('unsupported_video', '只支持 MP4 / MOV / WebM 视频');
  const r = await run(
    'ffprobe',
    ['-v', 'error', '-protocol_whitelist', 'file', '-print_format', 'json', '-show_format', '-show_streams', file],
    30_000,
  );
  if (r.code !== 0) throw new MediaError('invalid_video', '视频文件无法解析');
  let j: any;
  try {
    j = JSON.parse(r.stdout);
  } catch {
    throw new MediaError('invalid_video', '视频文件无法解析');
  }
  const fmt = String(j.format?.format_name ?? '');
  if (!/mov|mp4|matroska|webm/.test(fmt)) throw new MediaError('unsupported_video', `不支持的视频格式 ${fmt}`);
  const v = (j.streams ?? []).find((s: any) => s.codec_type === 'video' && s.disposition?.attached_pic !== 1);
  if (!v) throw new MediaError('no_video_stream', '文件里没有视频轨');
  let rotation = 0;
  for (const sd of v.side_data_list ?? []) if (typeof sd.rotation === 'number') rotation = sd.rotation;
  if (!rotation && v.tags?.rotate) rotation = Number(v.tags.rotate) || 0;
  rotation = ((Math.round(rotation / 90) * 90) % 360 + 360) % 360;
  let width = Number(v.width);
  let height = Number(v.height);
  if (rotation === 90 || rotation === 270) [width, height] = [height, width];
  let fps = parseRate(v.avg_frame_rate);
  if (!Number.isFinite(fps) || fps <= 0) fps = parseRate(v.r_frame_rate);
  if (!Number.isFinite(fps) || fps <= 0 || fps > 240) fps = 25;
  const duration = Number(j.format?.duration ?? v.duration);
  if (!Number.isFinite(duration) || duration <= 0) throw new MediaError('invalid_video', '无法读取视频时长');
  if (duration > config.maxVideoSeconds) throw new MediaError('video_too_long', `视频时长 ${duration.toFixed(1)} 秒，超过上限 ${config.maxVideoSeconds} 秒`);
  if (!width || !height) throw new MediaError('invalid_video', '无法读取视频尺寸');
  if (width * height > config.maxOutputPixels) throw new MediaError('video_too_large', `视频分辨率 ${width}x${height} 超过上限`);
  const transfer = String(v.color_transfer ?? '');
  return {
    container: sniff.container,
    width,
    height,
    rotation,
    fps,
    duration,
    hasAudio: (j.streams ?? []).some((s: any) => s.codec_type === 'audio'),
    hdr: transfer === 'smpte2084' || transfer === 'arib-std-b67',
    videoCodec: String(v.codec_name ?? ''),
  };
}

import { config } from '../config';
import { run } from '../media/probe';

export type Encoder = 'libx264' | 'h264_nvenc';

let resolved: Promise<Encoder> | null = null;

/**
 * 确认配置的编码器真的可用：h264_nvenc 需要宿主机有 NVIDIA 显卡并把驱动挂进容器，
 * 否则即使 FFmpeg 编译了它也会在第一帧失败。不可用时回退到 CPU 编码并打日志。
 */
export function resolveEncoder(log: (msg: string) => void = console.warn): Promise<Encoder> {
  if (!resolved) {
    resolved = (async () => {
      if (config.videoEncoder !== 'h264_nvenc') return 'libx264';
      const r = await run('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=black:s=256x256:d=0.2', '-c:v', 'h264_nvenc', '-f', 'null', '-'], 20_000).catch(() => null);
      if (r?.code === 0) return 'h264_nvenc';
      log(`VIDEO_ENCODER=h264_nvenc 不可用（${(r?.stderr ?? '无法启动 ffmpeg').trim().split('\n').pop()}），已回退到 libx264`);
      return 'libx264';
    })();
  }
  return resolved;
}

const CRF = { high: 18, medium: 22, low: 27 } as const;
const CQ = { high: 19, medium: 23, low: 28 } as const;

export function encoderArgs(enc: Encoder, quality: 'high' | 'medium' | 'low'): string[] {
  if (enc === 'h264_nvenc') {
    return ['-c:v', 'h264_nvenc', '-preset', 'p4', '-tune', 'hq', '-rc', 'vbr', '-cq', String(CQ[quality] ?? 23), '-b:v', '0', '-spatial-aq', '1', '-pix_fmt', 'yuv420p'];
  }
  return ['-c:v', 'libx264', '-preset', config.x264Preset, '-crf', String(CRF[quality] ?? 22), '-pix_fmt', 'yuv420p', '-threads', String(config.ffmpegThreads)];
}

/** 解码加速参数（放在底片 -i 之前） */
export function decodeArgs(enc: Encoder): string[] {
  return enc === 'h264_nvenc' && config.videoHwaccel === 'cuda' ? ['-hwaccel', 'cuda'] : [];
}

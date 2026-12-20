import type { AudioClip } from '@zhenyin/engine';

export interface MixInput {
  clip: AudioClip;
  /** FFmpeg 输入序号（同一文件可被多段复用） */
  input: number;
  /** 音频文件时长（秒） */
  fileDuration: number;
}

export interface AudioGraphOptions {
  hasBase: boolean;
  baseVolume: number;
  normalize: boolean;
  /** 出片片段在原视频上的起点与时长 */
  start: number;
  dur: number;
  inputs: MixInput[];
}

const f3 = (v: number) => (Math.round(v * 1000) / 1000).toString();
const FMT = 'aresample=48000,aformat=sample_fmts=fltp:channel_layouts=stereo';

interface Seg {
  m: MixInput;
  offset: number;
  len: number;
  delayMs: number;
  elapsed: number;
}

/**
 * 生成混音滤镜：底片原声（可调音量，也是“自动压低”的参照）+ 各音频轨 / 音效（裁剪、淡入淡出、延时到位）。
 * 没有任何需要处理的声音时返回 null，沿用直接拷贝原声的快速路径。
 */
export function buildAudioGraph(o: AudioGraphOptions): { filter: string; label: string; used: MixInput[] } | null {
  const end = o.start + o.dur;
  const segs: Seg[] = [];
  for (const m of o.inputs) {
    const c = m.clip;
    const s = Math.max(c.start, o.start);
    const e = Math.min(c.end, end);
    if (e - s < 0.01) continue;
    const offset = c.offset + (s - c.start);
    let len = e - s;
    if (!c.loop) len = Math.min(len, m.fileDuration - offset);
    if (len < 0.01) continue;
    segs.push({ m, offset, len, delayMs: Math.round((s - o.start) * 1000), elapsed: s - c.start });
  }

  const trivialBase = !o.hasBase || Math.abs(o.baseVolume - 1) < 1e-6;
  if (!segs.length && (!o.hasBase || (!o.normalize && trivialBase))) return null;

  const parts: string[] = [];
  // 同一输入被多段使用时先 asplit
  const uses = new Map<number, number>();
  for (const s of segs) uses.set(s.m.input, (uses.get(s.m.input) ?? 0) + 1);
  const taken = new Map<number, number>();
  for (const [input, n] of uses) {
    if (n > 1) parts.push(`[${input}:a]asplit=${n}${Array.from({ length: n }, (_, j) => `[i${input}_${j}]`).join('')}`);
  }
  const srcLabel = (input: number) => {
    if ((uses.get(input) ?? 0) <= 1) return `[${input}:a]`;
    const j = taken.get(input) ?? 0;
    taken.set(input, j + 1);
    return `[i${input}_${j}]`;
  };

  const labels: { label: string; duck: boolean }[] = [];
  segs.forEach((g, i) => {
    const c = g.m.clip;
    const chain = [FMT, `atrim=start=${f3(g.offset)}:duration=${f3(g.len)}`, 'asetpts=PTS-STARTPTS', `volume=${f3(c.volume)}`];
    if (c.fadeIn > g.elapsed + 1e-3) chain.push(`afade=t=in:st=0:d=${f3(Math.min(g.len, c.fadeIn - g.elapsed))}`);
    if (c.fadeOut > 0) chain.push(`afade=t=out:st=${f3(Math.max(0, g.len - c.fadeOut))}:d=${f3(Math.min(g.len, c.fadeOut))}`);
    if (g.delayMs > 0) chain.push(`adelay=${g.delayMs}|${g.delayMs}`);
    parts.push(`${srcLabel(g.m.input)}${chain.join(',')}[a${i}]`);
    labels.push({ label: `a${i}`, duck: c.duck });
  });

  // 底片原声：补齐到片段长度，作为混音的时间基准；没有原声时用静音代替
  if (o.hasBase) parts.push(`[0:a]${FMT},asetpts=PTS-STARTPTS,volume=${f3(o.baseVolume)},apad,atrim=duration=${f3(o.dur)}[base]`);
  else parts.push(`anullsrc=r=48000:cl=stereo,atrim=duration=${f3(o.dur)},aformat=sample_fmts=fltp[base]`);

  const ducks = o.hasBase && o.baseVolume > 0 ? labels.filter((s) => s.duck) : [];
  let baseLabel = 'base';
  if (ducks.length) {
    parts.push(`[base]asplit=${ducks.length + 1}[base0]${ducks.map((_, i) => `[sc${i}]`).join('')}`);
    baseLabel = 'base0';
    ducks.forEach((d, i) => {
      // 原声出现时把本轨压低（最多约 15dB），原声停下后约 0.4 秒恢复
      parts.push(`[${d.label}][sc${i}]sidechaincompress=threshold=0.015:ratio=12:attack=20:release=400:makeup=1[${d.label}d]`);
      d.label = `${d.label}d`;
    });
  }
  let tail = labels.length
    ? `[${baseLabel}]${labels.map((s) => `[${s.label}]`).join('')}amix=inputs=${labels.length + 1}:duration=first:dropout_transition=0:normalize=0`
    : `[${baseLabel}]anull`;
  // 叠加后防止削波；level=0 关闭限幅器自带的自动电平
  tail += ',alimiter=limit=0.97:level=0';
  if (o.normalize) tail += `,loudnorm=I=-16:TP=-1.5:LRA=11,${FMT}`;
  parts.push(`${tail}[aout]`);
  return { filter: parts.join(';'), label: 'aout', used: segs.map((s) => s.m) };
}

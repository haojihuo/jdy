/**
 * 内置音效与背景音乐：全部由代码合成（确定性，无版权风险），首次使用时生成 WAV 并缓存到数据目录。
 * 编辑器预览（/lib/<id>.wav）与出片混音用的是同一份文件。
 */
import fs from 'node:fs';
import path from 'node:path';
import { AUDIO_LIBRARY, LIBRARY_IDS } from '@zhenyin/engine';
import { config } from '../config';
import { randomToken } from '../util';

const SR = 48000;
/** 合成算法变更时递增，旧缓存自动失效 */
const LIB_VERSION = 'v1';
const TAU = Math.PI * 2;

function rng(seed: number) {
  let a = seed >>> 0;
  return () => {
    a = (a + 0x6d2b79f5) >>> 0;
    let t = a;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

class Buf {
  L: Float32Array;
  R: Float32Array;
  constructor(public n: number, public wrap = false) {
    this.L = new Float32Array(n);
    this.R = new Float32Array(n);
  }
  add(i: number, v: number, pan = 0) {
    if (this.wrap) i = ((i % this.n) + this.n) % this.n;
    else if (i < 0 || i >= this.n) return;
    const l = Math.cos((pan + 1) * Math.PI * 0.25);
    const r = Math.sin((pan + 1) * Math.PI * 0.25);
    this.L[i] += v * l * Math.SQRT2;
    this.R[i] += v * r * Math.SQRT2;
  }
}

/** 状态可变滤波器（Chamberlin），返回带通 / 低通 / 高通 */
function svf() {
  let low = 0;
  let band = 0;
  return (x: number, fc: number, q = 0.5) => {
    const f = 2 * Math.sin((Math.PI * Math.min(fc, SR / 6)) / SR);
    low += f * band;
    const high = x - low - q * band;
    band += f * high;
    return { low, band, high };
  };
}

// ---------------- 音效 ----------------
function sfx(id: string): Buf {
  const r = rng(id.length * 7919 + id.charCodeAt(4));
  switch (id) {
    case 'sfx_ding': {
      const b = new Buf(Math.round(SR * 1.4));
      const f = 1318.5;
      for (let i = 0; i < b.n; i++) {
        const t = i / SR;
        const a = Math.min(1, t / 0.003);
        const v = Math.sin(TAU * f * t) * Math.exp(-t / 0.4) + 0.45 * Math.sin(TAU * 2 * f * t) * Math.exp(-t / 0.18) + 0.2 * Math.sin(TAU * 3.01 * f * t) * Math.exp(-t / 0.08);
        b.add(i, a * v * 0.5);
      }
      return b;
    }
    case 'sfx_pop': {
      const b = new Buf(Math.round(SR * 0.22));
      let ph = 0;
      for (let i = 0; i < b.n; i++) {
        const t = i / SR;
        ph += (TAU * (260 + 760 * (1 - Math.exp(-t / 0.018)))) / SR;
        b.add(i, (Math.sin(ph) * Math.exp(-t / 0.045) + (r() - 0.5) * 0.3 * Math.exp(-t / 0.002)) * 0.8);
      }
      return b;
    }
    case 'sfx_whoosh': {
      const len = 0.9;
      const b = new Buf(Math.round(SR * len));
      const fl = svf();
      const fr = svf();
      for (let i = 0; i < b.n; i++) {
        const p = i / b.n;
        const env = Math.pow(Math.sin(Math.PI * p), 1.6);
        const fc = 300 + 2800 * Math.sin(Math.PI * Math.min(1, p * 1.2));
        const nL = fl(r() * 2 - 1, fc, 0.35).band;
        const nR = fr(r() * 2 - 1, fc * 1.07, 0.35).band;
        b.L[i] += nL * env * 0.9 * (1 - p * 0.6);
        b.R[i] += nR * env * 0.9 * (0.4 + p * 0.6);
      }
      return b;
    }
    case 'sfx_click': {
      const b = new Buf(Math.round(SR * 0.08));
      for (let i = 0; i < b.n; i++) {
        const t = i / SR;
        b.add(i, ((r() - 0.5) * Math.exp(-t / 0.0015) + Math.sin(TAU * 3200 * t) * Math.exp(-t / 0.006)) * 0.7);
      }
      return b;
    }
    case 'sfx_impact': {
      const b = new Buf(Math.round(SR * 1.8));
      let ph = 0;
      const f = svf();
      for (let i = 0; i < b.n; i++) {
        const t = i / SR;
        ph += (TAU * (40 + 60 * Math.exp(-t / 0.09))) / SR;
        const body = Math.sin(ph) * Math.exp(-t / 0.55);
        const crack = f(r() * 2 - 1, 900, 0.7).low * Math.exp(-t / 0.07);
        const sub = Math.sin(TAU * 33 * t) * Math.exp(-t / 0.9) * 0.5;
        b.add(i, Math.tanh((body + crack * 1.4 + sub) * 1.6) * 0.75);
      }
      return b;
    }
    case 'sfx_coin': {
      const b = new Buf(Math.round(SR * 0.55));
      for (let i = 0; i < b.n; i++) {
        const t = i / SR;
        const f = t < 0.08 ? 987.8 : 1318.5;
        const tt = t < 0.08 ? t : t - 0.08;
        const env = t < 0.08 ? 1 : Math.exp(-tt / 0.16);
        let v = 0;
        for (let k = 1; k <= 7; k += 2) v += Math.sin(TAU * f * k * t) / k;
        b.add(i, v * env * 0.32);
      }
      return b;
    }
    case 'sfx_sparkle': {
      const b = new Buf(Math.round(SR * 1.2));
      for (let k = 0; k < 14; k++) {
        const at = Math.round((0.02 + r() * 0.85) * SR);
        const f = 2200 + r() * 3200;
        const pan = r() * 1.6 - 0.8;
        const amp = 0.18 + r() * 0.16;
        for (let j = 0; j < SR * 0.25; j++) {
          const t = j / SR;
          b.add(at + j, Math.sin(TAU * f * t) * Math.exp(-t / 0.05) * amp * Math.min(1, t / 0.002), pan);
        }
      }
      return b;
    }
    case 'sfx_riser':
    default: {
      const len = 2.2;
      const b = new Buf(Math.round(SR * len));
      let ph = 0;
      const f = svf();
      for (let i = 0; i < b.n; i++) {
        const p = i / b.n;
        const t = i / SR;
        ph += (TAU * 180 * Math.pow(7, p)) / SR;
        const env = Math.pow(p, 2) * (p > 0.97 ? (1 - p) / 0.03 : 1);
        const noise = f(r() * 2 - 1, 400 + 6000 * p, 0.4).high;
        b.add(i, (Math.sin(ph) * 0.5 + noise * 0.5) * env * 0.8, Math.sin(TAU * 0.5 * t) * 0.3);
      }
      return b;
    }
  }
}

// ---------------- 背景音乐（无缝循环） ----------------
const NOTE: Record<string, number> = { C: 0, 'C#': 1, D: 2, Eb: 3, E: 4, F: 5, 'F#': 6, G: 7, Ab: 8, A: 9, Bb: 10, B: 11 };
const hz = (name: string, oct: number) => 440 * Math.pow(2, (NOTE[name] + (oct - 4) * 12 - 9) / 12);

interface Chord {
  root: string;
  notes: string[];
}

function bgm(id: string): Buf {
  const style = id === 'bgm_tech' ? 'tech' : id === 'bgm_warm' ? 'warm' : 'bright';
  const bpm = style === 'tech' ? 110 : style === 'warm' ? 80 : 120;
  const bars = 8;
  const beat = 60 / bpm;
  const n = Math.round(bars * 4 * beat * SR);
  const b = new Buf(n, true);
  const r = rng(style.length * 104729);
  const prog: Chord[] =
    style === 'tech'
      ? [{ root: 'A', notes: ['A', 'C', 'E'] }, { root: 'F', notes: ['F', 'A', 'C'] }, { root: 'C', notes: ['C', 'E', 'G'] }, { root: 'G', notes: ['G', 'B', 'D'] }]
      : style === 'warm'
        ? [{ root: 'F', notes: ['F', 'A', 'C'] }, { root: 'A', notes: ['A', 'C', 'E'] }, { root: 'Bb', notes: ['Bb', 'D', 'F'] }, { root: 'C', notes: ['C', 'E', 'G'] }]
        : [{ root: 'C', notes: ['C', 'E', 'G'] }, { root: 'G', notes: ['G', 'B', 'D'] }, { root: 'A', notes: ['A', 'C', 'E'] }, { root: 'F', notes: ['F', 'A', 'C'] }];

  const at = (beatIdx: number) => Math.round(beatIdx * beat * SR);
  const tone = (start: number, f: number, dur: number, amp: number, pan: number, kind: 'pluck' | 'pad' | 'bass' | 'piano' | 'lead') => {
    const len = Math.round((dur + (kind === 'pad' ? 0.8 : 0.6)) * SR);
    let lp = 0;
    for (let j = 0; j < len; j++) {
      const t = j / SR;
      let env: number;
      let v: number;
      switch (kind) {
        case 'pluck':
          env = Math.min(1, t / 0.004) * Math.exp(-t / 0.22);
          v = Math.sin(TAU * f * t) + 0.45 * Math.sin(TAU * 2 * f * t) * Math.exp(-t / 0.08) + 0.2 * Math.sin(TAU * 3 * f * t) * Math.exp(-t / 0.05);
          break;
        case 'piano':
          env = Math.min(1, t / 0.006) * Math.exp(-t / 0.9);
          v = Math.sin(TAU * f * t) + 0.4 * Math.sin(TAU * 2.001 * f * t) * Math.exp(-t / 0.4) + 0.15 * Math.sin(TAU * 3.003 * f * t) * Math.exp(-t / 0.2);
          break;
        case 'bass':
          env = Math.min(1, t / 0.006) * (t < dur ? 0.85 + 0.15 * Math.exp(-t / 0.1) : Math.exp(-(t - dur) / 0.05) * 0.85);
          v = Math.sin(TAU * f * t) + 0.25 * Math.sin(TAU * 2 * f * t);
          if (style === 'tech') {
            // 锯齿近似 + 简单低通，带一点“咕噜”感
            let s = 0;
            for (let k = 1; k <= 6; k++) s += Math.sin(TAU * f * k * t) / k;
            lp += (s - lp) * 0.18;
            v = lp * 1.2;
          }
          break;
        case 'lead':
          env = Math.min(1, t / 0.01) * Math.exp(-t / 0.35);
          v = Math.sin(TAU * f * t + 0.6 * Math.sin(TAU * f * 2 * t) * Math.exp(-t / 0.2));
          break;
        default: {
          // pad：多个轻微失谐的谐波叠加，慢起慢落
          env = Math.min(1, t / 0.5) * (t < dur ? 1 : Math.max(0, 1 - (t - dur) / 0.8));
          v = 0;
          for (const d of [-0.004, 0, 0.005]) for (let k = 1; k <= 4; k++) v += Math.sin(TAU * f * (1 + d) * k * t + k) / (k * k);
          v *= 0.35;
        }
      }
      b.add(start + j, v * env * amp, pan);
    }
  };
  const kick = (start: number, amp: number) => {
    let ph = 0;
    for (let j = 0; j < SR * 0.35; j++) {
      const t = j / SR;
      ph += (TAU * (45 + 85 * Math.exp(-t / 0.035))) / SR;
      b.add(start + j, Math.sin(ph) * Math.exp(-t / 0.22) * amp);
    }
  };
  const hat = (start: number, amp: number, pan: number) => {
    const f = svf();
    for (let j = 0; j < SR * 0.06; j++) {
      const t = j / SR;
      b.add(start + j, f(r() * 2 - 1, 8000, 0.3).high * Math.exp(-t / 0.018) * amp, pan);
    }
  };
  const clap = (start: number, amp: number) => {
    const f = svf();
    for (let j = 0; j < SR * 0.25; j++) {
      const t = j / SR;
      const burst = t < 0.02 ? 0.6 + 0.4 * Math.sin(TAU * 120 * t) : 1;
      b.add(start + j, f(r() * 2 - 1, 1400, 0.6).band * Math.exp(-t / 0.09) * amp * burst);
    }
  };

  for (let bar = 0; bar < bars; bar++) {
    const ch = prog[Math.floor(bar / 2) % prog.length];
    const b0 = bar * 4;
    const tones = ch.notes.map((x, i) => hz(x, NOTE[x] < NOTE[ch.notes[0]] ? 5 : 4) * (i === 0 ? 1 : 1));
    if (style === 'bright') {
      if (bar % 2 === 0) tones.forEach((f, i) => tone(at(b0), f, beat * 8, 0.05, i * 0.4 - 0.4, 'pad'));
      for (let k = 0; k < 8; k++) {
        const f = tones[[0, 1, 2, 1, 0, 2, 1, 2][k]] * 2;
        tone(at(b0 + k * 0.5), f, beat * 0.5, 0.11, k % 2 ? 0.35 : -0.35, 'pluck');
      }
      for (let k = 0; k < 4; k++) {
        tone(at(b0 + k), hz(ch.root, 2), beat * 0.9, 0.2, 0, 'bass');
        kick(at(b0 + k), 0.5);
        hat(at(b0 + k + 0.5), 0.12, 0.3);
      }
      clap(at(b0 + 1), 0.16);
      clap(at(b0 + 3), 0.16);
    } else if (style === 'tech') {
      tones.forEach((f, i) => tone(at(b0), f, beat * 4, 0.045, i * 0.5 - 0.5, 'pad'));
      for (let k = 0; k < 16; k++) {
        tone(at(b0 + k * 0.25), hz(ch.root, 2), beat * 0.2, k % 4 === 0 ? 0.2 : 0.13, 0, 'bass');
        hat(at(b0 + k * 0.25), k % 2 ? 0.05 : 0.09, k % 4 < 2 ? -0.3 : 0.3);
      }
      for (let k = 0; k < 4; k++) kick(at(b0 + k), 0.55);
      clap(at(b0 + 1), 0.12);
      clap(at(b0 + 3), 0.12);
      if (bar % 2 === 1) [0, 0.75, 1.5, 2.5].forEach((o, i) => tone(at(b0 + o), tones[i % 3] * 4, beat * 0.5, 0.06, 0.5, 'lead'));
    } else {
      tones.forEach((f, i) => tone(at(b0), f, beat * 4, 0.04, i * 0.5 - 0.5, 'pad'));
      tones.forEach((f, i) => tone(at(b0 + i * 0.12), f, beat * 2, 0.1, i * 0.3 - 0.3, 'piano'));
      [1.5, 2, 3, 3.5].forEach((o, i) => tone(at(b0 + o), tones[(i + 1) % 3] * 2, beat, 0.07, 0.2, 'piano'));
      tone(at(b0), hz(ch.root, 2), beat * 3.8, 0.16, 0, 'bass');
    }
  }

  // 乒乓延迟营造空间感（环形写入，循环处无缝）
  const d = Math.round(beat * 0.75 * SR);
  for (let pass = 0; pass < 2; pass++) {
    for (let i = 0; i < n; i++) {
      const j = (i + d) % n;
      b.R[j] += b.L[i] * 0.22;
      b.L[j] += b.R[i] * 0.22;
    }
  }
  return b;
}

function toWav(b: Buf, peak: number): Buffer {
  let m = 1e-9;
  for (let i = 0; i < b.n; i++) m = Math.max(m, Math.abs(b.L[i]), Math.abs(b.R[i]));
  const g = peak / m;
  const out = Buffer.alloc(44 + b.n * 4);
  out.write('RIFF', 0, 'ascii');
  out.writeUInt32LE(36 + b.n * 4, 4);
  out.write('WAVE', 8, 'ascii');
  out.write('fmt ', 12, 'ascii');
  out.writeUInt32LE(16, 16);
  out.writeUInt16LE(1, 20);
  out.writeUInt16LE(2, 22);
  out.writeUInt32LE(SR, 24);
  out.writeUInt32LE(SR * 4, 28);
  out.writeUInt16LE(4, 32);
  out.writeUInt16LE(16, 34);
  out.write('data', 36, 'ascii');
  out.writeUInt32LE(b.n * 4, 40);
  for (let i = 0; i < b.n; i++) {
    out.writeInt16LE(Math.max(-32767, Math.min(32767, Math.round(b.L[i] * g * 32767))), 44 + i * 4);
    out.writeInt16LE(Math.max(-32767, Math.min(32767, Math.round(b.R[i] * g * 32767))), 46 + i * 4);
  }
  return out;
}

export function synthesize(id: string): Buffer {
  const kind = AUDIO_LIBRARY.find((a) => a.id === id)?.kind;
  if (!kind) throw new Error(`unknown library audio ${id}`);
  return kind === 'bgm' ? toWav(bgm(id), 0.7) : toWav(sfx(id), 0.85);
}

function libDir() {
  return path.join(config.dataDir, 'library', LIB_VERSION);
}

const pending = new Map<string, Promise<string>>();

/** 返回内置音频文件路径，不存在时先合成 */
export async function libraryFile(id: string): Promise<string> {
  if (!LIBRARY_IDS.has(id)) throw new Error(`unknown library audio ${id}`);
  const file = path.join(libDir(), `${id}.wav`);
  if (fs.existsSync(file)) return file;
  let p = pending.get(id);
  if (!p) {
    p = (async () => {
      fs.mkdirSync(libDir(), { recursive: true });
      const tmp = `${file}.${randomToken(4)}`;
      fs.writeFileSync(tmp, synthesize(id));
      fs.renameSync(tmp, file);
      return file;
    })().finally(() => pending.delete(id));
    pending.set(id, p);
  }
  return p;
}

export function libraryDuration(id: string): number {
  const file = path.join(libDir(), `${id}.wav`);
  try {
    return (fs.statSync(file).size - 44) / (SR * 4);
  } catch {
    return 0;
  }
}

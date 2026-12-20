/**
 * 《低代码》60 秒配乐：纯程序合成（48kHz 立体声 WAV）
 * 层次：低频持续音 · 和弦铺底 · 代码雨滴答 · 上升音效 · 重击（BRAAM）· 心跳鼓 · 曲速呼啸 · 混响
 * 重击时间与画面切换对齐：16.0 / 26.0 / 37.4 / 46.0 / 55.0
 */
import fs from 'node:fs';

const SR = 48000;
const DUR = 60;
const LEN = SR * DUR;
const OUT = process.argv[2] ?? '/repo/film/out/score.wav';
const L = new Float32Array(LEN);
const Rr = new Float32Array(LEN);
const verbIn = new Float32Array(LEN);
const TAU = Math.PI * 2;
const clamp = (v: number, a = 0, b = 1) => Math.max(a, Math.min(b, v));
const ss = (a: number, b: number, x: number) => {
  const t = clamp((x - a) / (b - a));
  return t * t * (3 - 2 * t);
};
let seed = 12345;
const rnd = () => ((seed = (seed * 1664525 + 1013904223) >>> 0) / 4294967296) * 2 - 1;

// ---------- 低频持续音 ----------
for (let i = 0; i < LEN; i++) {
  const t = i / SR;
  const env = ss(0, 5, t) * (0.55 + 0.45 * ss(15.5, 16.5, t)) * (1 - ss(57.5, 60, t));
  const lfo = 1 + 0.003 * Math.sin(TAU * 0.13 * t);
  const v = (Math.sin(TAU * 55 * lfo * t) + 0.5 * Math.sin(TAU * 82.41 * t + 0.3) + 0.25 * Math.sin(TAU * 110.3 * t)) * 0.11 * env;
  L[i] += v;
  Rr[i] += v;
}

// ---------- 和弦铺底 ----------
const chords: [number, number, number[]][] = [
  [0, 16, [220, 261.63, 329.63]], // Am
  [16, 26, [174.61, 220, 261.63, 349.23]], // F
  [26, 37.4, [130.81, 196, 261.63, 329.63]], // C
  [37.4, 46, [196, 246.94, 293.66, 392]], // G
  [46, 55, [220, 261.63, 329.63, 440]], // Am（上行张力）
  [55, 60, [130.81, 164.81, 196, 261.63, 329.63, 392, 523.25]], // C 大和弦收尾
];
for (const [a, b, notes] of chords) {
  const s0 = Math.floor(Math.max(0, a - 1) * SR);
  const s1 = Math.min(LEN, Math.floor((b + 1.2) * SR));
  for (let i = s0; i < s1; i++) {
    const t = i / SR;
    const env = ss(a - 0.8, a + 1.2, t) * (1 - ss(b - 0.2, b + 1.2, t));
    const lvl = (t < 16 ? 0.035 : t < 55 ? 0.05 : 0.07) * env * (1 - ss(58, 60, t));
    let l = 0;
    let r = 0;
    for (const f of notes) {
      const trem = 1 + 0.15 * Math.sin(TAU * 0.25 * t + f);
      l += (Math.sin(TAU * f * 0.997 * t) + 0.3 * Math.sin(TAU * f * 2.003 * t)) * trem;
      r += (Math.sin(TAU * f * 1.003 * t) + 0.3 * Math.sin(TAU * f * 1.997 * t)) * trem;
    }
    L[i] += l * lvl;
    Rr[i] += r * lvl;
    verbIn[i] += (l + r) * lvl * 0.4;
  }
}

// ---------- 代码雨滴答（逐渐加速） ----------
{
  let t = 6.2;
  let k = 0;
  while (t < 15.4) {
    const s0 = Math.floor(t * SR);
    const pan = k++ % 2 ? 0.7 : 1.3;
    let prev = 0;
    for (let j = 0; j < SR * 0.012; j++) {
      const n = rnd();
      const hp = n - prev;
      prev = n;
      const v = hp * Math.exp(-j / (SR * 0.003)) * 0.18 * (0.5 + 0.5 * ss(6, 14, t));
      L[s0 + j] += v * (2 - pan);
      Rr[s0 + j] += v * pan;
    }
    t += 0.5 - 0.38 * ss(6, 15, t);
  }
}

// ---------- 上升音效（13.5 → 16.0） ----------
{
  let lp = 0;
  let ph = 0;
  for (let i = Math.floor(13.5 * SR); i < 16 * SR; i++) {
    const t = i / SR;
    const p = (t - 13.5) / 2.5;
    const cut = 0.02 + 0.5 * p * p;
    lp += (rnd() - lp) * cut;
    ph += (TAU * (200 + 2200 * p * p)) / SR;
    const v = (lp * 0.5 + Math.sin(ph) * 0.15) * p * p * 0.55;
    L[i] += v;
    Rr[i] += v;
    verbIn[i] += v * 0.5;
  }
}

// ---------- 重击 ----------
function braam(t0: number, gain: number) {
  const s0 = Math.floor(t0 * SR);
  let ph = 0;
  let sub = 0;
  let lp = 0;
  for (let j = 0; j < SR * 4.5 && s0 + j < LEN; j++) {
    const t = j / SR;
    const f = 38 + 62 * Math.exp(-t * 2.2);
    ph += (TAU * f) / SR;
    sub += (TAU * 44) / SR;
    const saw = Math.sin(ph) + 0.5 * Math.sin(ph * 2) + 0.33 * Math.sin(ph * 3) + 0.25 * Math.sin(ph * 4.01);
    lp += (rnd() - lp) * 0.08;
    const v = Math.tanh((saw * 0.6 * Math.exp(-t * 0.9) + Math.sin(sub) * 0.8 * Math.exp(-t * 1.4)) * 1.8) * gain + lp * Math.exp(-t * 7) * gain * 1.2;
    L[s0 + j] += v;
    Rr[s0 + j] += v;
    verbIn[s0 + j] += v * 0.35;
  }
}
braam(2.0, 0.22);
for (const [t, gn] of [[16.0, 0.6], [26.0, 0.42], [37.4, 0.45], [46.0, 0.5], [55.0, 0.7]] as const) braam(t, gn);

// ---------- 心跳鼓 ----------
function kick(t0: number, gain: number) {
  const s0 = Math.floor(t0 * SR);
  let ph = 0;
  for (let j = 0; j < SR * 0.4 && s0 + j < LEN; j++) {
    const t = j / SR;
    ph += (TAU * (45 + 110 * Math.exp(-t * 28))) / SR;
    const v = Math.sin(ph) * Math.exp(-t * 9) * gain;
    L[s0 + j] += v;
    Rr[s0 + j] += v;
  }
}
function hat(t0: number, gain: number, pan: number) {
  const s0 = Math.floor(t0 * SR);
  let prev = 0;
  for (let j = 0; j < SR * 0.05 && s0 + j < LEN; j++) {
    const n = rnd();
    const v = (n - prev) * Math.exp(-j / (SR * 0.012)) * gain;
    prev = n;
    L[s0 + j] += v * (1 - pan);
    Rr[s0 + j] += v * pan;
  }
}
{
  let t = 26.0;
  while (t < 54.8) {
    const bpm = t < 46 ? 96 : 96 + 54 * ss(46, 54.5, t);
    const beat = 60 / bpm;
    kick(t, t < 37.4 ? 0.45 : 0.55);
    if (t > 37.4) {
      hat(t + beat / 2, 0.09, 0.35);
      if (t > 46) hat(t + beat / 4, 0.06, 0.65);
    }
    t += beat;
  }
}

// ---------- 曲速呼啸 ----------
{
  let lp = 0;
  for (let i = Math.floor(45.2 * SR); i < 55 * SR; i++) {
    const t = i / SR;
    const p = clamp((t - 46) / 8.8);
    const sw = t < 46 ? ss(45.2, 46, t) : 0.4 + 0.6 * p * p;
    lp += (rnd() - lp) * (0.03 + 0.25 * p);
    const pan = 0.5 + 0.4 * Math.sin(TAU * 0.7 * t);
    const v = lp * sw * 0.5;
    L[i] += v * (1 - pan) * 1.4;
    Rr[i] += v * pan * 1.4;
  }
}

// ---------- 混响（Schroeder：4 个梳状 + 2 个全通） ----------
{
  const comb = (d: number, fb: number) => {
    const buf = new Float32Array(d);
    let k = 0;
    return (x: number) => {
      const y = buf[k];
      buf[k] = x + y * fb;
      k = (k + 1) % d;
      return y;
    };
  };
  const allp = (d: number, g: number) => {
    const buf = new Float32Array(d);
    let k = 0;
    return (x: number) => {
      const b = buf[k];
      const y = -x * g + b;
      buf[k] = x + b * g;
      k = (k + 1) % d;
      return y;
    };
  };
  const s = SR / 44100;
  const cs = [1557, 1617, 1491, 1422].map((d) => comb(Math.floor(d * s * 1.6), 0.83));
  const a1 = allp(Math.floor(225 * s), 0.5);
  const a2 = allp(Math.floor(556 * s), 0.5);
  const off = Math.floor(0.011 * SR);
  for (let i = 0; i < LEN; i++) {
    let y = 0;
    for (const c of cs) y += c(verbIn[i]);
    y = a2(a1(y * 0.25));
    L[i] += y * 0.55;
    if (i + off < LEN) Rr[i + off] += y * 0.55;
  }
}

// ---------- 母带：软削波 + 归一化 + 淡出 ----------
let peak = 0;
for (let i = 0; i < LEN; i++) {
  const t = i / SR;
  const f = (1 - ss(59, 60, t)) * ss(0, 0.05, t);
  L[i] = Math.tanh(L[i] * 1.3) * f;
  Rr[i] = Math.tanh(Rr[i] * 1.3) * f;
  peak = Math.max(peak, Math.abs(L[i]), Math.abs(Rr[i]));
}
const norm = 0.89 / (peak || 1);
const buf = Buffer.alloc(44 + LEN * 4);
buf.write('RIFF', 0);
buf.writeUInt32LE(36 + LEN * 4, 4);
buf.write('WAVE', 8);
buf.write('fmt ', 12);
buf.writeUInt32LE(16, 16);
buf.writeUInt16LE(1, 20);
buf.writeUInt16LE(2, 22);
buf.writeUInt32LE(SR, 24);
buf.writeUInt32LE(SR * 4, 28);
buf.writeUInt16LE(4, 32);
buf.writeUInt16LE(16, 34);
buf.write('data', 36);
buf.writeUInt32LE(LEN * 4, 40);
for (let i = 0; i < LEN; i++) {
  buf.writeInt16LE(Math.round(clamp(L[i] * norm, -1, 1) * 32767), 44 + i * 4);
  buf.writeInt16LE(Math.round(clamp(Rr[i] * norm, -1, 1) * 32767), 46 + i * 4);
}
fs.mkdirSync(require('node:path').dirname(OUT), { recursive: true });
fs.writeFileSync(OUT, buf);
console.log(`score → ${OUT}  peak ${peak.toFixed(2)}`);

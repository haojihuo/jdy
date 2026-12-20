import { audioClips, clipGain, type TemplateDoc } from '@zhenyin/engine';
import { useEffect, useRef, type MutableRefObject } from 'react';
import type { Clock } from './clock';

interface Voice {
  url: string;
  el: HTMLAudioElement;
  gain: GainNode | null;
}

let actx: AudioContext | null = null;
function audioCtx(): AudioContext | null {
  if (actx) return actx;
  try {
    actx = new AudioContext();
  } catch {
    actx = null;
  }
  return actx;
}

/**
 * 编辑器试听：按引擎算出的同一组声音段（audioClips），跟随播放头播放音频轨和图层音效。
 * 音量 > 100% 与淡入淡出用 WebAudio 增益实现；“自动压低”只在出片时生效。
 */
export function useAudioPreview(p: {
  clock: Clock;
  docRef: MutableRefObject<TemplateDoc | null>;
  valuesRef: MutableRefObject<Record<string, string>>;
  urlOf: (src: string) => string | null;
  muted: boolean;
  videoRef: MutableRefObject<HTMLVideoElement | null>;
}) {
  const voices = useRef(new Map<string, Voice>());
  const urlOfRef = useRef(p.urlOf);
  urlOfRef.current = p.urlOf;
  const mutedRef = useRef(p.muted);
  mutedRef.current = p.muted;

  useEffect(() => {
    let raf = 0;
    const tick = () => {
      raf = requestAnimationFrame(tick);
      const doc = p.docRef.current;
      if (!doc) return;
      const v = p.videoRef.current;
      if (v) v.volume = Math.min(1, doc.audio.base_volume);
      const D = doc.canvas.ref_duration;
      const t = p.clock.t;
      const playing = p.clock.playing && !mutedRef.current;
      const clips = audioClips({ doc, values: p.valuesRef.current, images: {}, width: 1, height: 1, duration: D });
      const seen = new Set<string>();
      for (const c of clips) {
        const url = urlOfRef.current(c.src);
        if (!url) continue;
        seen.add(c.id);
        let vo = voices.current.get(c.id);
        if (!vo || vo.url !== url) {
          if (vo) vo.el.pause();
          const el = new Audio(url);
          el.preload = 'auto';
          let gain: GainNode | null = null;
          const ctx = audioCtx();
          if (ctx) {
            try {
              const src = ctx.createMediaElementSource(el);
              gain = ctx.createGain();
              src.connect(gain).connect(ctx.destination);
            } catch {
              gain = null;
            }
          }
          vo = { url, el, gain };
          voices.current.set(c.id, vo);
        }
        const dur = Number.isFinite(vo.el.duration) ? vo.el.duration : 0;
        const playEnd = c.loop || !dur ? c.end : Math.min(c.end, c.start + Math.max(0, dur - c.offset));
        const active = playing && t >= c.start && t < playEnd;
        if (!active) {
          if (!vo.el.paused) vo.el.pause();
          continue;
        }
        let local = c.offset + (t - c.start);
        if (c.loop && dur > 0) local %= dur;
        const g = clipGain(c, t, playEnd);
        if (vo.gain) {
          vo.gain.gain.value = g;
          vo.el.volume = 1;
        } else vo.el.volume = Math.min(1, g);
        if (vo.el.paused) {
          vo.el.currentTime = local;
          audioCtx()?.resume().catch(() => {});
          vo.el.play().catch(() => {});
        } else if (Math.abs(vo.el.currentTime - local) > 0.3) vo.el.currentTime = local;
      }
      for (const [id, vo] of voices.current) {
        if (!seen.has(id)) {
          vo.el.pause();
          voices.current.delete(id);
        }
      }
    };
    raf = requestAnimationFrame(tick);
    return () => {
      cancelAnimationFrame(raf);
      for (const vo of voices.current.values()) vo.el.pause();
      voices.current.clear();
    };
  }, [p.clock]);
}

/** 单次试听一个音频（检查器里的“试听”按钮） */
let probeEl: HTMLAudioElement | null = null;
export function audition(url: string | null, volume = 1) {
  if (probeEl) {
    probeEl.pause();
    probeEl = null;
  }
  if (!url) return;
  probeEl = new Audio(url);
  probeEl.volume = Math.min(1, volume);
  probeEl.play().catch(() => {});
  const el = probeEl;
  window.setTimeout(() => el.pause(), 8000);
}

const peakCache = new Map<string, Promise<{ peaks: Float32Array; duration: number } | null>>();

/** 波形峰值（时间轴上画音频轨） */
export function loadPeaks(url: string): Promise<{ peaks: Float32Array; duration: number } | null> {
  let p = peakCache.get(url);
  if (!p) {
    p = (async () => {
      try {
        const buf = await (await fetch(url, { credentials: 'same-origin' })).arrayBuffer();
        const ctx = new OfflineAudioContext(1, 1, 48000);
        const audio = await ctx.decodeAudioData(buf);
        const ch = audio.getChannelData(0);
        const N = 600;
        const peaks = new Float32Array(N);
        const step = Math.max(1, Math.floor(ch.length / N));
        for (let i = 0; i < N; i++) {
          let m = 0;
          for (let j = i * step; j < Math.min(ch.length, (i + 1) * step); j += 4) m = Math.max(m, Math.abs(ch[j]));
          peaks[i] = m;
        }
        let max = 1e-6;
        for (const v of peaks) max = Math.max(max, v);
        for (let i = 0; i < N; i++) peaks[i] /= max;
        return { peaks, duration: audio.duration };
      } catch {
        return null;
      }
    })();
    peakCache.set(url, p);
  }
  return p;
}

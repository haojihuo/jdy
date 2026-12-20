import { resolveWindow, type AudioTrack, type Layer, type TemplateDoc } from '@zhenyin/engine';
import { useEffect, useMemo, useRef, useState } from 'react';
import { loadPeaks } from './audioPreview';
import { useClockT, type Clock } from './clock';
import { TYPE_ICON, clamp, snapT, timecode, updateLayer, updateTrack } from './model';

interface Props {
  doc: TemplateDoc;
  clock: Clock;
  selected: string | null;
  onSelect: (id: string) => void;
  commit: (f: (d: TemplateDoc) => TemplateDoc, key?: string) => void;
  readOnly: boolean;
  onSeek: (t: number) => void;
  audioUrl: (src: string) => string | null;
  values: Record<string, string>;
}

function fmt(s: number) {
  const m = Math.floor(s / 60);
  const r = s - m * 60;
  return `${String(m).padStart(2, '0')}:${(Math.round(r * 10) / 10).toString().padStart(2, '0')}`;
}

function Playhead({ clock, D }: { clock: Clock; D: number }) {
  const t = useClockT(clock);
  return <div className="tl-playhead" style={{ left: `${(t / D) * 100}%` }} />;
}

/** 音频轨色条里的波形：按入点偏移与循环取样 */
function Wave({ url, a }: { url: string | null; a: AudioTrack }) {
  const [data, setData] = useState<{ peaks: Float32Array; duration: number } | null>(null);
  useEffect(() => {
    let live = true;
    setData(null);
    if (url) loadPeaks(url).then((d) => live && setData(d));
    return () => {
      live = false;
    };
  }, [url]);
  const path = useMemo(() => {
    if (!data || data.duration <= 0) return '';
    const len = a.time.out - a.time.in;
    const N = 160;
    let d = 'M0 1';
    for (let k = 0; k <= N; k++) {
      let tau = a.offset + (k / N) * len;
      if (a.loop) tau %= data.duration;
      const v = tau >= data.duration ? 0 : data.peaks[Math.min(data.peaks.length - 1, Math.floor((tau / data.duration) * data.peaks.length))];
      d += ` L${((k / N) * 100).toFixed(2)} ${(1 - v * 0.9).toFixed(3)}`;
    }
    for (let k = N; k >= 0; k--) {
      let tau = a.offset + (k / N) * len;
      if (a.loop) tau %= data.duration;
      const v = tau >= data.duration ? 0 : data.peaks[Math.min(data.peaks.length - 1, Math.floor((tau / data.duration) * data.peaks.length))];
      d += ` L${((k / N) * 100).toFixed(2)} ${(1 + v * 0.9).toFixed(3)}`;
    }
    return d + ' Z';
  }, [data, a.offset, a.loop, a.time.in, a.time.out]);
  if (!path) return null;
  return (
    <svg className="wave" viewBox="0 0 100 2" preserveAspectRatio="none" aria-hidden="true">
      <path d={path} />
    </svg>
  );
}

type Item = { kind: 'layer'; l: Layer } | { kind: 'track'; a: AudioTrack };

export function Timeline({ doc, clock, selected, onSelect, commit, readOnly, onSeek, audioUrl, values }: Props) {
  const D = doc.canvas.ref_duration;
  const trackRef = useRef<HTMLDivElement>(null);
  const [tip, setTip] = useState<{ x: number; text: string } | null>(null);
  const items: Item[] = [...[...doc.layers].reverse().map((l) => ({ kind: 'layer' as const, l })), ...doc.audio.tracks.map((a) => ({ kind: 'track' as const, a }))];

  const ticks = useMemo(() => {
    const steps = [0.5, 1, 2, 5, 10, 15, 30, 60, 120, 300];
    const step = steps.find((s) => D / s <= 12) ?? 600;
    const out: number[] = [];
    for (let s = 0; s <= D + 1e-6; s += step) out.push(s);
    return { step, out };
  }, [D]);

  const seekAt = (clientX: number) => {
    const r = trackRef.current!.getBoundingClientRect();
    onSeek(snapT(clamp(((clientX - r.left) / r.width) * D, 0, D)));
  };

  const startSeek = (e: React.PointerEvent) => {
    if ((e.target as HTMLElement).closest('.tl-bar')) return;
    seekAt(e.clientX);
    const mv = (ev: PointerEvent) => seekAt(ev.clientX);
    window.addEventListener('pointermove', mv);
    window.addEventListener('pointerup', () => window.removeEventListener('pointermove', mv), { once: true });
  };

  const startBar = (e: React.PointerEvent, id: string, time: { in: number; out: number }, isTrack: boolean, mode: 'move' | 'l' | 'r') => {
    e.stopPropagation();
    onSelect(id);
    if (readOnly) return;
    const r = trackRef.current!.getBoundingClientRect();
    const x0 = e.clientX;
    const s0 = time.in;
    const e0 = time.out;
    const len = e0 - s0;
    const mv = (ev: PointerEvent) => {
      const dt = ((ev.clientX - x0) / r.width) * D;
      let ns = s0;
      let ne = e0;
      if (mode === 'move') {
        ns = snapT(clamp(s0 + dt, 0, Math.max(0, D - len)));
        ne = snapT(ns + len);
      } else if (mode === 'l') ns = snapT(clamp(s0 + dt, 0, e0 - 0.2));
      else ne = snapT(clamp(e0 + dt, s0 + 0.2, D));
      if (isTrack) commit((d) => updateTrack(d, id, (x) => ({ ...x, time: { ...x.time, in: ns, out: ne } })), `tl:${id}`);
      else commit((d) => updateLayer(d, id, (x) => ({ ...x, time: { ...x.time, in: ns, out: ne } })), `tl:${id}`);
      onSeek(mode === 'r' ? Math.max(0, ne - 1 / 25) : ns);
      setTip({ x: ev.clientX - r.left, text: `${timecode(ns)} → ${timecode(ne)}` });
    };
    window.addEventListener('pointermove', mv);
    window.addEventListener('pointerup', () => {
      window.removeEventListener('pointermove', mv);
      setTip(null);
    }, { once: true });
  };

  useEffect(() => () => setTip(null), []);

  const resolveUrl = (src: string) => {
    const m = /^\{\{([a-z][a-z0-9_]{0,31})\}\}$/.exec(src);
    return audioUrl(m ? (values[m[1]] ?? '') : src);
  };

  return (
    <div className="timeline">
      <div className="tl-names">
        <div className="tl-corner">图层 · {doc.layers.length}{doc.audio.tracks.length ? ` · 音频 ${doc.audio.tracks.length}` : ''}</div>
        {items.map((it) =>
          it.kind === 'layer' ? (
            <div key={it.l.id} className={`tl-name${it.l.id === selected ? ' on' : ''}`} onClick={() => onSelect(it.l.id)}>
              <span className="ic">{TYPE_ICON[it.l.type]}</span>
              <span className="nm">{it.l.name}</span>
              {it.l.sfx && <span className="anchor" title="出现时有音效">♪</span>}
              {it.l.time.anchor === 'end' && <span className="anchor" title="相对片尾">⇥</span>}
            </div>
          ) : (
            <div key={it.a.id} className={`tl-name audio${it.a.id === selected ? ' on' : ''}`} onClick={() => onSelect(it.a.id)}>
              <span className="ic">♪</span>
              <span className="nm">{it.a.name}</span>
              {it.a.duck && <span className="anchor" title="原声出现时自动压低">⤓</span>}
            </div>
          ),
        )}
      </div>
      <div className="tl-main" ref={trackRef} onPointerDown={startSeek}>
        <div className="tl-ruler">
          {ticks.out.map((s) => (
            <div key={s} className="tick" style={{ left: `${(s / D) * 100}%` }}>
              <span>{fmt(s)}</span>
            </div>
          ))}
        </div>
        {items.map((it) => {
          if (it.kind === 'track') {
            const a = it.a;
            const len = a.time.out - a.time.in;
            return (
              <div key={a.id} className="tl-track">
                <div
                  className={`tl-bar audio${a.id === selected ? ' on' : ''}`}
                  data-testid={`bar-${a.id}`}
                  style={{ left: `${(a.time.in / D) * 100}%`, width: `${(len / D) * 100}%` }}
                  onPointerDown={(e) => startBar(e, a.id, a.time, true, 'move')}
                >
                  <Wave url={resolveUrl(a.src)} a={a} />
                  {a.fade_in > 0 && <div className="hatch en" style={{ width: `${Math.min(100, (a.fade_in / len) * 100)}%` }} />}
                  {a.fade_out > 0 && <div className="hatch ex" style={{ width: `${Math.min(100, (a.fade_out / len) * 100)}%` }} />}
                  <span className="lbl">{a.name}</span>
                  {!readOnly && <div className="h l" onPointerDown={(e) => startBar(e, a.id, a.time, true, 'l')} />}
                  {!readOnly && <div className="h r" onPointerDown={(e) => startBar(e, a.id, a.time, true, 'r')} />}
                </div>
              </div>
            );
          }
          const l = it.l;
          const w = resolveWindow(l, D, D);
          const len = l.time.out - l.time.in;
          return (
            <div key={l.id} className="tl-track">
              <div
                className={`tl-bar ${l.type}${l.id === selected ? ' on' : ''}`}
                data-testid={`bar-${l.id}`}
                style={{ left: `${(l.time.in / D) * 100}%`, width: `${(len / D) * 100}%` }}
                onPointerDown={(e) => startBar(e, l.id, l.time, false, 'move')}
              >
                {w && w.enterDur > 0 && <div className="hatch en" style={{ width: `${(w.enterDur / len) * 100}%` }} />}
                {w && w.exitDur > 0 && <div className="hatch ex" style={{ width: `${(w.exitDur / len) * 100}%` }} />}
                {l.sfx && <span className="sfx-mark" title="出现音效">♪</span>}
                <span className="lbl">{l.name}</span>
                {!readOnly && <div className="h l" onPointerDown={(e) => startBar(e, l.id, l.time, false, 'l')} />}
                {!readOnly && <div className="h r" onPointerDown={(e) => startBar(e, l.id, l.time, false, 'r')} />}
              </div>
            </div>
          );
        })}
        {items.length === 0 && <div className="tl-empty">还没有图层。点击左侧「添加」里的按钮添加文字、贴纸、音频等。</div>}
        <Playhead clock={clock} D={D} />
        {tip && (
          <div className="tl-tip" style={{ left: tip.x + 12 }}>
            {tip.text}
          </div>
        )}
      </div>
    </div>
  );
}

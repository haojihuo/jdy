import {
  AUDIO_LIBRARY, ENTER_TYPES, EXIT_TYPES, LOOP_TYPES, ASPECTS, ASPECT_POLICIES, QR_ECL, STICKER_IDS, STICKER_LABEL,
  drawSticker, interpolate, layoutText, qrMatrix,
  type AudioTrack, type Ctx2D, type ImageLayer, type Layer, type MosaicLayer, type QrLayer, type ShapeLayer, type StickerLayer, type TemplateDoc, type TextLayer,
} from '@zhenyin/engine';
import { useEffect, useMemo, useRef } from 'react';
import type { AssetView } from '../api';
import { audition } from './audioPreview';
import { ColorInput, Field, NumInput, Toggle } from './fields';
import {
  ASPECT_LABEL, ENTER_LABEL, EXIT_LABEL, LOOP_LABEL, POLICY_LABEL, TYPE_LABEL, canvasSize, clamp, newVariable, snapT, timecode, updateLayer, updateTrack,
} from './model';

interface Props {
  doc: TemplateDoc;
  selected: string | null;
  commit: (f: (d: TemplateDoc) => TemplateDoc, key?: string) => void;
  values: Record<string, string>;
  fontsReady: number;
  imageAssets: AssetView[];
  audioAssets: AssetView[];
  onUploadImage: () => Promise<AssetView | null>;
  onUploadAudio: () => Promise<AssetView | null>;
  onUploadSample: () => void;
  audioUrl: (src: string) => string | null;
  sample: AssetView | null;
  readOnly: boolean;
  onPreviewAnim: (l: Layer, which: 'enter' | 'exit') => void;
  onDelete: (id: string) => void;
  onDuplicate: (id: string) => void;
  onMove: (id: string, dir: 1 | -1) => void;
}

type Up = (f: (x: any) => any, key: string) => void;

let measureCtx: CanvasRenderingContext2D | null = null;

export function Inspector(p: Props) {
  const l = p.doc.layers.find((x) => x.id === p.selected) ?? null;
  const tr = l ? null : (p.doc.audio.tracks.find((x) => x.id === p.selected) ?? null);
  return (
    <aside className="ed-right" data-testid="inspector">
      <fieldset disabled={p.readOnly} className="plain">
        {l ? <LayerPanel {...p} l={l} /> : tr ? <TrackPanel {...p} a={tr} /> : <CanvasPanel {...p} />}
      </fieldset>
    </aside>
  );
}

function CanvasPanel(p: Props) {
  const c = p.doc.canvas;
  const set = (patch: Partial<TemplateDoc['canvas']>) => p.commit((d) => ({ ...d, canvas: { ...d.canvas, ...patch } }));
  const setAudio = (patch: Partial<TemplateDoc['audio']>, key: string) => p.commit((d) => ({ ...d, audio: { ...d.audio, ...patch } }), `audio:${key}`);
  const sampleRatio = p.sample?.width && p.sample?.height ? p.sample.width / p.sample.height : null;
  const { w, h } = canvasSize(c.aspect);
  const mismatch = sampleRatio && Math.abs(sampleRatio - w / h) / (w / h) > 0.02;
  return (
    <>
      <div className="pnl">
        <div className="pnl-h">画布设置</div>
        <Field label="画面比例" htmlFor="insp-aspect">
          <select id="insp-aspect" value={c.aspect} onChange={(e) => set({ aspect: e.target.value as any })}>
            {ASPECTS.map((a) => (
              <option key={a} value={a}>{ASPECT_LABEL[a]}</option>
            ))}
          </select>
        </Field>
        <Field label="出片时视频比例不同" htmlFor="insp-policy" hint="调用方传入的视频比例与模板不同时如何处理">
          <select id="insp-policy" value={c.aspect_policy} onChange={(e) => set({ aspect_policy: e.target.value as any })}>
            {ASPECT_POLICIES.map((a) => (
              <option key={a} value={a}>{POLICY_LABEL[a]}</option>
            ))}
          </select>
        </Field>
        <Field label="示例视频" hint={p.sample ? `${p.sample.width}×${p.sample.height} · ${p.sample.duration?.toFixed(2)} 秒` : '用于预览和试渲染，不影响正式出片'}>
          <button className="ebtn" onClick={p.onUploadSample}>{p.sample ? '更换示例视频' : '上传示例视频'}</button>
        </Field>
        {mismatch && <div className="warn">示例视频比例与模板比例不同，预览按{c.aspect_policy === 'pad' ? '加黑边' : '居中裁切'}显示。</div>}
        <Field label="时间轴长度（秒）" htmlFor="insp-dur" hint="通常等于示例视频时长；锚定片尾的图层以此为参照">
          <NumInput id="insp-dur" value={c.ref_duration} min={0.5} max={36000} step={0.5} onChange={(v) => set({ ref_duration: v })} />
        </Field>
      </div>
      <div className="pnl">
        <div className="pnl-h">声音</div>
        <Field label="原视频音量 %" htmlFor="insp-basevol" hint="0 为静音；超过 100% 只在出片时生效">
          <NumInput id="insp-basevol" value={p.doc.audio.base_volume * 100} min={0} max={200} step={5} digits={0} onChange={(v) => setAudio({ base_volume: v / 100 }, 'bv')} />
        </Field>
        <Toggle id="insp-normalize" label="响度统一（出片统一到 -16 LUFS，适合短视频平台）" checked={p.doc.audio.normalize} onChange={(v) => setAudio({ normalize: v }, 'norm')} />
      </div>
      <div className="pnl">
        <div className="help">
          <b>操作提示</b>
          <ul>
            <li>点击画面或时间轴选中图层，拖动改位置，拖右侧蓝色手柄改宽度，形状和打码还可拖底部手柄改高度</li>
            <li>拖动时间轴色条改出现区间，拖两端改入点、出点</li>
            <li>空格播放，← → 逐帧，Shift 加速；Delete 删除；Ctrl+Z 撤销</li>
            <li>勾选底部「声音」后播放可试听音频轨与音效</li>
          </ul>
        </div>
      </div>
    </>
  );
}

function LayerPanel(p: Props & { l: Layer }) {
  const { l } = p;
  const up: Up = (f, key) => p.commit((d) => updateLayer(d, l.id, f), `${l.id}:${key}`);
  const D = p.doc.canvas.ref_duration;
  const isMosaic = l.type === 'mosaic';
  return (
    <>
      <div className="pnl">
        <div className="pnl-h">
          <span data-testid="insp-type">{TYPE_LABEL[l.type]}图层</span>
          <span className="pnl-actions">
            <button className="lnk" title="上移一层" onClick={() => p.onMove(l.id, 1)}>上移</button>
            <button className="lnk" title="下移一层" onClick={() => p.onMove(l.id, -1)}>下移</button>
            <button className="lnk" title="复制 Ctrl+D" onClick={() => p.onDuplicate(l.id)}>复制</button>
            <button className="lnk danger" title="删除 Delete" onClick={() => p.onDelete(l.id)}>删除</button>
          </span>
        </div>
        <Field label="图层名称" htmlFor="insp-name">
          <input id="insp-name" value={l.name} maxLength={60} onChange={(e) => up((x) => ({ ...x, name: e.target.value }), 'name')} />
        </Field>
        {l.type === 'text' && <TextContent {...p} l={l} up={up} />}
        {l.type === 'image' && <ImageSource {...p} l={l} up={up} />}
        {l.type === 'shape' && <ShapeProps l={l} up={up} />}
        {l.type === 'sticker' && <StickerProps {...p} l={l} up={up} />}
        {l.type === 'qrcode' && <QrProps {...p} l={l} up={up} />}
        {l.type === 'mosaic' && <MosaicProps l={l} up={up} />}
      </div>

      <div className="pnl">
        <div className="pnl-h">位置与尺寸</div>
        <div className="row3">
          <Field label="X %" htmlFor="insp-x"><NumInput id="insp-x" value={l.x * 100} min={0} max={100} step={0.5} digits={1} onChange={(v) => up((x) => ({ ...x, x: v / 100 }), 'x')} /></Field>
          <Field label="Y %" htmlFor="insp-y"><NumInput id="insp-y" value={l.y * 100} min={0} max={100} step={0.5} digits={1} onChange={(v) => up((x) => ({ ...x, y: v / 100 }), 'y')} /></Field>
          <Field label={l.type === 'text' ? '框宽 %' : '宽 %'} htmlFor="insp-w"><NumInput id="insp-w" value={l.w * 100} min={1} max={100} step={1} digits={1} onChange={(v) => up((x) => ({ ...x, w: v / 100 }), 'w')} /></Field>
        </div>
        {(l.type === 'shape' || l.type === 'mosaic') && (
          <div className="row3">
            <Field label="高 %（占画面高）" htmlFor="insp-h"><NumInput id="insp-h" value={l.h * 100} min={0.2} max={100} step={0.5} digits={1} onChange={(v) => up((x) => ({ ...x, h: v / 100 }), 'h')} /></Field>
          </div>
        )}
        {!isMosaic && (
          <div className="row3">
            <Field label="旋转 °" htmlFor="insp-rot"><NumInput id="insp-rot" value={l.rotation} min={-180} max={180} step={1} digits={0} onChange={(v) => up((x) => ({ ...x, rotation: v }), 'rot')} /></Field>
            <Field label="不透明 %" htmlFor="insp-op"><NumInput id="insp-op" value={l.opacity * 100} min={0} max={100} step={5} digits={0} onChange={(v) => up((x) => ({ ...x, opacity: v / 100 }), 'op')} /></Field>
            <Field label="居中">
              <button className="ebtn sm" onClick={() => up((x) => ({ ...x, x: 0.5 }), 'cx')}>水平居中</button>
            </Field>
          </div>
        )}
      </div>

      {l.type === 'text' && <TextStyle {...p} l={l} up={up} />}

      <div className="pnl">
        <div className="pnl-h">时间与动画</div>
        <div className="row2">
          <Field label="入点（秒）" htmlFor="insp-in">
            <NumInput id="insp-in" value={l.time.in} min={0} max={D} step={0.04} onChange={(v) => up((x) => ({ ...x, time: { ...x.time, in: snapT(clamp(v, 0, x.time.out - 0.04)) } }), 'tin')} />
          </Field>
          <Field label="出点（秒）" htmlFor="insp-out">
            <NumInput id="insp-out" value={l.time.out} min={0} max={36000} step={0.04} onChange={(v) => up((x) => ({ ...x, time: { ...x.time, out: snapT(Math.max(v, x.time.in + 0.04)) } }), 'tout')} />
          </Field>
        </div>
        <div className="hint tc-hint">{timecode(l.time.in)} → {timecode(l.time.out)} · 共 {Math.round((l.time.out - l.time.in) * 25)} 帧</div>
        <Field label="时间锚点" htmlFor="insp-anchor" hint={l.time.anchor === 'end' ? '出片视频更长或更短时，图层与片尾的距离保持不变' : '从视频开头计时'}>
          <select id="insp-anchor" value={l.time.anchor} onChange={(e) => up((x) => ({ ...x, time: { ...x.time, anchor: e.target.value } }), 'anchor')}>
            <option value="start">相对片头</option>
            <option value="end">相对片尾</option>
          </select>
        </Field>
        {!isMosaic &&
          (['enter', 'exit'] as const).map((k) => (
            <div className="anim-box" key={k}>
              <div className="t">
                <i />
                {k === 'enter' ? '进入动画' : '退出动画'}
                <button className="lnk" onClick={() => p.onPreviewAnim(l, k)}>预览</button>
              </div>
              <div className="row2">
                <select
                  id={`insp-${k}-type`}
                  aria-label={k === 'enter' ? '进入动画类型' : '退出动画类型'}
                  value={l[k].type}
                  onChange={(e) => up((x) => ({ ...x, [k]: { type: e.target.value, dur: e.target.value === 'none' ? 0 : x[k].dur || (e.target.value === 'count_up' ? 1.5 : 0.5) } }), `${k}t`)}
                >
                  {(k === 'enter' ? ENTER_TYPES : EXIT_TYPES)
                    .filter((t) => l.type === 'text' || (t !== 'typewriter' && t !== 'count_up'))
                    .map((t) => (
                      <option key={t} value={t}>{(k === 'enter' ? ENTER_LABEL : EXIT_LABEL)[t]}</option>
                    ))}
                </select>
                <NumInput id={`insp-${k}-dur`} value={l[k].dur} min={0} max={10} step={0.1} disabled={l[k].type === 'none'} onChange={(v) => up((x) => ({ ...x, [k]: { ...x[k], dur: v } }), `${k}d`)} />
              </div>
              {k === 'enter' && l.enter.type === 'count_up' && <div className="hint">文字里的数字从 0 滚动到目标值，例如「已服务 12,800 位学员」</div>}
            </div>
          ))}
        {!isMosaic && (
          <div className="anim-box">
            <div className="t"><i />循环动画（显示期间持续）</div>
            <div className="row2">
              <select id="insp-loop" aria-label="循环动画类型" value={l.loop.type} onChange={(e) => up((x) => ({ ...x, loop: { ...x.loop, type: e.target.value } }), 'loopt')}>
                {LOOP_TYPES.map((t) => (
                  <option key={t} value={t}>{LOOP_LABEL[t]}</option>
                ))}
              </select>
              <NumInput id="insp-loop-speed" value={l.loop.speed} min={0.1} max={5} step={0.1} disabled={l.loop.type === 'none'} onChange={(v) => up((x) => ({ ...x, loop: { ...x.loop, speed: v } }), 'loops')} />
            </div>
          </div>
        )}
      </div>

      {!isMosaic && <SfxPanel {...p} l={l} up={up} />}
    </>
  );
}

/** 音频来源下拉：音频变量 / 内置音效与音乐 / 已上传音频 */
function AudioSourceSelect(p: Props & { id: string; value: string; onChange: (v: string) => void; prefer: 'sfx' | 'bgm' }) {
  const vars = p.doc.variables.filter((v) => v.type === 'audio');
  const lib = AUDIO_LIBRARY;
  return (
    <select id={p.id} value={p.value} onChange={(e) => p.onChange(e.target.value)}>
      <option value="">（未设置）</option>
      {(p.prefer === 'sfx' ? (['sfx', 'bgm'] as const) : (['bgm', 'sfx'] as const)).map((kind) => (
          <optgroup key={kind} label={kind === 'sfx' ? '内置音效' : '内置背景音乐'}>
            {lib
              .filter((a) => a.kind === kind)
              .map((a) => (
                <option key={a.id} value={`lib:${a.id}`}>{a.label}</option>
              ))}
          </optgroup>
        ))}
      {vars.length > 0 && (
        <optgroup label="音频变量（调用方传入）">
          {vars.map((v) => (
            <option key={v.key} value={`{{${v.key}}}`}>{`{{${v.key}}}`} {v.label}</option>
          ))}
        </optgroup>
      )}
      {p.audioAssets.length > 0 && (
        <optgroup label="已上传音频">
          {p.audioAssets.map((a) => (
            <option key={a.id} value={`asset:${a.id}`}>{a.original_name || a.id}{a.duration ? ` · ${a.duration.toFixed(1)}s` : ''}</option>
          ))}
        </optgroup>
      )}
    </select>
  );
}

function SfxPanel(p: Props & { l: Layer; up: Up }) {
  const { l, up } = p;
  return (
    <div className="pnl">
      <div className="pnl-h">出现音效</div>
      <Toggle id="insp-sfx" label="图层出现时播放音效" checked={!!l.sfx} onChange={(v) => up((x) => ({ ...x, sfx: v ? { src: 'lib:sfx_pop', volume: 1 } : null }), 'sfx')} />
      {l.sfx && (
        <>
          <div className="row2">
            <Field label="音效" htmlFor="insp-sfx-src">
              <AudioSourceSelect {...p} id="insp-sfx-src" prefer="sfx" value={l.sfx.src} onChange={(v) => up((x) => ({ ...x, sfx: { ...x.sfx, src: v } }), 'sfxs')} />
            </Field>
            <Field label="音量 %" htmlFor="insp-sfx-vol">
              <NumInput id="insp-sfx-vol" value={l.sfx.volume * 100} min={0} max={200} step={5} digits={0} onChange={(v) => up((x) => ({ ...x, sfx: { ...x.sfx, volume: v / 100 } }), 'sfxv')} />
            </Field>
          </div>
          <button className="ebtn sm" onClick={() => audition(p.audioUrl(interpolate(l.sfx!.src, p.values) || l.sfx!.src), l.sfx!.volume)}>试听</button>
        </>
      )}
    </div>
  );
}

function TrackPanel(p: Props & { a: AudioTrack }) {
  const { a } = p;
  const up = (f: (x: AudioTrack) => AudioTrack, key: string) => p.commit((d) => updateTrack(d, a.id, f), `${a.id}:${key}`);
  const D = p.doc.canvas.ref_duration;
  const asset = a.src.startsWith('asset:') ? p.audioAssets.find((x) => `asset:${x.id}` === a.src) : null;
  return (
    <>
      <div className="pnl">
        <div className="pnl-h">
          <span data-testid="insp-type">音频轨</span>
          <span className="pnl-actions">
            <button className="lnk danger" onClick={() => p.onDelete(a.id)}>删除</button>
          </span>
        </div>
        <Field label="名称" htmlFor="insp-name">
          <input id="insp-name" value={a.name} maxLength={60} onChange={(e) => up((x) => ({ ...x, name: e.target.value }), 'name')} />
        </Field>
        <Field label="音频来源" htmlFor="insp-track-src" hint="可选内置音乐、上传的音频，或绑定音频变量让调用方每次传不同的音乐 / 口播">
          <AudioSourceSelect {...p} id="insp-track-src" prefer="bgm" value={a.src} onChange={(v) => up((x) => ({ ...x, src: v }), 'src')} />
        </Field>
        <div className="chips">
          <button
            className="new"
            onClick={async () => {
              const r = await p.onUploadAudio();
              if (r) up((x) => ({ ...x, src: `asset:${r.id}` }), 'src');
            }}
          >
            上传音频
          </button>
          <button
            className="new"
            onClick={() => {
              const v = newVariable(p.doc, 'audio');
              p.commit((d) => updateTrack({ ...d, variables: [...d.variables, v] }, a.id, (x) => ({ ...x, src: `{{${v.key}}}` })));
            }}
          >
            + 新建音频变量并绑定
          </button>
          <button className="new" onClick={() => audition(p.audioUrl(interpolate(a.src, p.values) || a.src), a.volume)}>试听</button>
        </div>
        {asset?.duration && <div className="hint">文件时长 {asset.duration.toFixed(2)} 秒</div>}
      </div>
      <div className="pnl">
        <div className="pnl-h">时间</div>
        <div className="row2">
          <Field label="入点（秒）" htmlFor="insp-in">
            <NumInput id="insp-in" value={a.time.in} min={0} max={D} step={0.04} onChange={(v) => up((x) => ({ ...x, time: { ...x.time, in: snapT(clamp(v, 0, x.time.out - 0.04)) } }), 'tin')} />
          </Field>
          <Field label="出点（秒）" htmlFor="insp-out">
            <NumInput id="insp-out" value={a.time.out} min={0} max={36000} step={0.04} onChange={(v) => up((x) => ({ ...x, time: { ...x.time, out: snapT(Math.max(v, x.time.in + 0.04)) } }), 'tout')} />
          </Field>
        </div>
        <div className="row2">
          <Field label="时间锚点" htmlFor="insp-anchor">
            <select id="insp-anchor" value={a.time.anchor} onChange={(e) => up((x) => ({ ...x, time: { ...x.time, anchor: e.target.value as any } }), 'anchor')}>
              <option value="start">相对片头</option>
              <option value="end">相对片尾</option>
            </select>
          </Field>
          <Field label="从音频第几秒开始" htmlFor="insp-offset">
            <NumInput id="insp-offset" value={a.offset} min={0} max={36000} step={0.1} onChange={(v) => up((x) => ({ ...x, offset: v }), 'off')} />
          </Field>
        </div>
        <Toggle id="insp-loop-audio" label="音频比区间短时循环播放" checked={a.loop} onChange={(v) => up((x) => ({ ...x, loop: v }), 'loop')} />
      </div>
      <div className="pnl">
        <div className="pnl-h">音量</div>
        <div className="row3">
          <Field label="音量 %" htmlFor="insp-vol"><NumInput id="insp-vol" value={a.volume * 100} min={0} max={200} step={5} digits={0} onChange={(v) => up((x) => ({ ...x, volume: v / 100 }), 'vol')} /></Field>
          <Field label="淡入 秒" htmlFor="insp-fi"><NumInput id="insp-fi" value={a.fade_in} min={0} max={10} step={0.1} onChange={(v) => up((x) => ({ ...x, fade_in: v }), 'fi')} /></Field>
          <Field label="淡出 秒" htmlFor="insp-fo"><NumInput id="insp-fo" value={a.fade_out} min={0} max={10} step={0.1} onChange={(v) => up((x) => ({ ...x, fade_out: v }), 'fo')} /></Field>
        </div>
        <Toggle id="insp-duck" label="原视频有人声时自动压低（出片时生效，可用试渲染听效果）" checked={a.duck} onChange={(v) => up((x) => ({ ...x, duck: v }), 'duck')} />
      </div>
    </>
  );
}

function TextContent(p: Props & { l: TextLayer; up: Up }) {
  const { l, up } = p;
  const textVars = p.doc.variables.filter((v) => v.type === 'text');
  const fit = useMemo(() => {
    if (!measureCtx) measureCtx = document.createElement('canvas').getContext('2d');
    const { w, h } = canvasSize(p.doc.canvas.aspect);
    return layoutText(measureCtx as unknown as Ctx2D, l, interpolate(l.text, p.values), w, h);
  }, [l, p.values, p.doc.canvas.aspect, p.fontsReady]);
  const insert = (key: string) => up((x) => ({ ...x, text: `${x.text}{{${key}}}` }), 'text-ins');
  const addVar = () => {
    const v = newVariable(p.doc, 'text');
    p.commit((d) => ({
      ...d,
      variables: [...d.variables, v],
      layers: d.layers.map((x) => (x.id === l.id && x.type === 'text' ? { ...x, text: `${x.text}{{${v.key}}}` } : x)),
    }));
  };
  return (
    <>
      <Field label="内容（{{变量}} 会在出片时替换）" htmlFor="insp-text">
        <textarea id="insp-text" value={l.text} maxLength={500} rows={3} onChange={(e) => up((x) => ({ ...x, text: e.target.value }), 'text')} />
      </Field>
      <div className="chips">
        {textVars.map((v) => (
          <button key={v.key} onClick={() => insert(v.key)} title={v.label}>+{`{{${v.key}}}`}</button>
        ))}
        <button className="new" onClick={addVar}>+ 新建变量并插入</button>
      </div>
      {fit.truncated ? (
        <div className="warn" data-testid="fit-warn">当前测试数据过长：缩到 {Math.round(fit.scale * 100)}% 仍放不下，已截断</div>
      ) : fit.scale < 0.995 ? (
        <div className="warn" data-testid="fit-warn">当前测试数据较长：已自动缩小到 {Math.round(fit.scale * 100)}%</div>
      ) : null}
      <div className="row2">
        <Field label="超出框宽时" htmlFor="insp-overflow">
          <select id="insp-overflow" value={l.overflow} onChange={(e) => up((x) => ({ ...x, overflow: e.target.value }), 'ov')}>
            <option value="shrink">先缩小字号，再截断</option>
            <option value="wrap">自动换行</option>
            <option value="ellipsis">直接截断加省略号</option>
          </select>
        </Field>
        {l.overflow === 'wrap' ? (
          <Field label="最多行数" htmlFor="insp-lines"><NumInput id="insp-lines" value={l.max_lines} min={1} max={10} digits={0} onChange={(v) => up((x) => ({ ...x, max_lines: Math.round(v) }), 'ml')} /></Field>
        ) : (
          <Field label="最小缩放 %" htmlFor="insp-minscale"><NumInput id="insp-minscale" value={l.min_scale * 100} min={30} max={100} step={5} digits={0} onChange={(v) => up((x) => ({ ...x, min_scale: v / 100 }), 'ms')} /></Field>
        )}
      </div>
    </>
  );
}

function ImageSource(p: Props & { l: ImageLayer; up: Up }) {
  const { l, up } = p;
  const imgVars = p.doc.variables.filter((v) => v.type === 'image');
  const addVar = () => {
    const v = newVariable(p.doc, 'image');
    p.commit((d) => ({ ...d, variables: [...d.variables, v], layers: d.layers.map((x) => (x.id === l.id ? { ...x, src: `{{${v.key}}}` } : x)) }));
  };
  return (
    <>
      <Field label="图片来源" htmlFor="insp-src" hint="绑定图片变量后，调用方每次可传不同图片">
        <select id="insp-src" value={l.src} onChange={(e) => up((x) => ({ ...x, src: e.target.value }), 'src')}>
          <option value="">（未设置）</option>
          {imgVars.length > 0 && (
            <optgroup label="图片变量">
              {imgVars.map((v) => (
                <option key={v.key} value={`{{${v.key}}}`}>{`{{${v.key}}}`} {v.label}</option>
              ))}
            </optgroup>
          )}
          {p.imageAssets.length > 0 && (
            <optgroup label="固定图片">
              {p.imageAssets.map((a) => (
                <option key={a.id} value={`asset:${a.id}`}>{a.original_name || a.id}</option>
              ))}
            </optgroup>
          )}
        </select>
      </Field>
      <div className="chips">
        <button className="new" onClick={addVar}>+ 新建图片变量并绑定</button>
        <button
          className="new"
          onClick={async () => {
            const a = await p.onUploadImage();
            if (a) up((x) => ({ ...x, src: `asset:${a.id}` }), 'src');
          }}
        >
          上传固定图片
        </button>
      </div>
      <Field label="圆角 %" htmlFor="insp-radius"><NumInput id="insp-radius" value={l.radius * 100} min={0} max={50} digits={0} onChange={(v) => up((x) => ({ ...x, radius: v / 100 }), 'rad')} /></Field>
    </>
  );
}

function ShapeProps({ l, up }: { l: ShapeLayer; up: Up }) {
  return (
    <>
      <div className="row2">
        <Field label="形状" htmlFor="insp-shape">
          <select id="insp-shape" value={l.shape} onChange={(e) => up((x) => ({ ...x, shape: e.target.value }), 'shape')}>
            <option value="rect">矩形 / 圆角矩形</option>
            <option value="ellipse">椭圆 / 圆形</option>
          </select>
        </Field>
        {l.shape === 'rect' && (
          <Field label="圆角 %" htmlFor="insp-radius"><NumInput id="insp-radius" value={l.radius * 100} min={0} max={50} digits={0} onChange={(v) => up((x) => ({ ...x, radius: v / 100 }), 'rad')} /></Field>
        )}
      </div>
      <div className="style-row">
        <Toggle id="insp-fill" label="填充" checked={l.fill.enabled} onChange={(v) => up((x) => ({ ...x, fill: { ...x.fill, enabled: v } }), 'fe')} />
        {l.fill.enabled && <ColorInput id="insp-fill-color" value={l.fill.color} onChange={(c) => up((x) => ({ ...x, fill: { ...x.fill, color: c } }), 'fc')} alpha />}
      </div>
      {l.fill.enabled && (
        <>
          <div className="style-row">
            <Toggle id="insp-grad" label="渐变" checked={!!l.fill.color2} onChange={(v) => up((x) => ({ ...x, fill: { ...x.fill, color2: v ? '#7a3cff' : null } }), 'fg')} />
            {l.fill.color2 && <ColorInput value={l.fill.color2} onChange={(c) => up((x) => ({ ...x, fill: { ...x.fill, color2: c } }), 'fc2')} alpha />}
          </div>
          {l.fill.color2 && (
            <Field label="渐变角度 °" htmlFor="insp-angle"><NumInput id="insp-angle" value={l.fill.angle} min={-360} max={360} step={15} digits={0} onChange={(v) => up((x) => ({ ...x, fill: { ...x.fill, angle: v } }), 'fa')} /></Field>
          )}
        </>
      )}
      <div className="style-row">
        <Toggle id="insp-sstroke" label="描边" checked={l.stroke.enabled} onChange={(v) => up((x) => ({ ...x, stroke: { ...x.stroke, enabled: v } }), 'se')} />
        {l.stroke.enabled && (
          <>
            <ColorInput value={l.stroke.color} onChange={(c) => up((x) => ({ ...x, stroke: { ...x.stroke, color: c } }), 'sc')} alpha />
            <NumInput value={l.stroke.width * 1000} min={1} max={100} step={1} digits={0} onChange={(v) => up((x) => ({ ...x, stroke: { ...x.stroke, width: v / 1000 } }), 'sw')} />
          </>
        )}
      </div>
    </>
  );
}

function StickerThumb({ id, c1, c2, on, onClick }: { id: (typeof STICKER_IDS)[number]; c1: string; c2: string; on: boolean; onClick: () => void }) {
  const ref = useRef<HTMLCanvasElement>(null);
  useEffect(() => {
    const g = ref.current!.getContext('2d')!;
    g.clearRect(0, 0, 44, 44);
    g.save();
    g.translate(22, 22);
    drawSticker(g as any, id, 36, c1, c2);
    g.restore();
  }, [id, c1, c2]);
  return (
    <button className={`stk${on ? ' on' : ''}`} title={STICKER_LABEL[id]} aria-label={`贴纸 ${STICKER_LABEL[id]}`} onClick={onClick}>
      <canvas ref={ref} width={44} height={44} />
    </button>
  );
}

function StickerProps(p: Props & { l: StickerLayer; up: Up }) {
  const { l, up } = p;
  return (
    <>
      <div className="stk-grid" data-testid="sticker-grid">
        {STICKER_IDS.map((id) => (
          <StickerThumb key={id} id={id} c1={l.color} c2={l.color2} on={l.sticker === id} onClick={() => up((x) => ({ ...x, sticker: id }), 'stk')} />
        ))}
      </div>
      <div className="row2">
        <Field label="主色" htmlFor="insp-c1"><ColorInput id="insp-c1" value={l.color} onChange={(c) => up((x) => ({ ...x, color: c }), 'c1')} alpha /></Field>
        <Field label="辅色" htmlFor="insp-c2"><ColorInput id="insp-c2" value={l.color2} onChange={(c) => up((x) => ({ ...x, color2: c }), 'c2')} alpha /></Field>
      </div>
      <Field label="贴纸文字（可留空，可用 {{变量}}）" htmlFor="insp-label">
        <input id="insp-label" value={l.label} maxLength={36} onChange={(e) => up((x) => ({ ...x, label: e.target.value }), 'label')} />
      </Field>
      <Field label="文字颜色" htmlFor="insp-lc"><ColorInput id="insp-lc" value={l.label_color} onChange={(c) => up((x) => ({ ...x, label_color: c }), 'lc')} alpha /></Field>
    </>
  );
}

function QrProps(p: Props & { l: QrLayer; up: Up }) {
  const { l, up } = p;
  const textVars = p.doc.variables.filter((v) => v.type === 'text');
  const resolved = interpolate(l.content, p.values);
  const ok = resolved ? !!qrMatrix(resolved, l.ecl) : true;
  return (
    <>
      <Field label="二维码内容（链接或文字，可用 {{变量}}）" htmlFor="insp-qr">
        <textarea id="insp-qr" value={l.content} maxLength={500} rows={2} onChange={(e) => up((x) => ({ ...x, content: e.target.value }), 'qr')} />
      </Field>
      <div className="chips">
        {textVars.map((v) => (
          <button key={v.key} onClick={() => up((x) => ({ ...x, content: `{{${v.key}}}` }), 'qr-var')} title={v.label}>={`{{${v.key}}}`}</button>
        ))}
        <button
          className="new"
          onClick={() => {
            const v = { ...newVariable(p.doc, 'text'), key: p.doc.variables.some((x) => x.key === 'link') ? newVariable(p.doc, 'text').key : 'link', label: '二维码链接', max_len: 300 };
            p.commit((d) => updateLayer({ ...d, variables: [...d.variables, v] }, l.id, (x) => ({ ...(x as QrLayer), content: `{{${v.key}}}` })));
          }}
        >
          + 新建链接变量并绑定
        </button>
      </div>
      {!ok && <div className="warn" data-testid="qr-warn">当前内容超出二维码容量，请缩短内容或降低容错等级</div>}
      <div className="row2">
        <Field label="前景色" htmlFor="insp-qfg"><ColorInput id="insp-qfg" value={l.fg} onChange={(c) => up((x) => ({ ...x, fg: c }), 'fg')} /></Field>
        <Field label="背景色" htmlFor="insp-qbg"><ColorInput id="insp-qbg" value={l.bg} onChange={(c) => up((x) => ({ ...x, bg: c }), 'bg')} /></Field>
      </div>
      <div className="row2">
        <Field label="容错等级" htmlFor="insp-ecl" hint="等级越高越耐遮挡，能容纳的内容越少">
          <select id="insp-ecl" value={l.ecl} onChange={(e) => up((x) => ({ ...x, ecl: e.target.value }), 'ecl')}>
            {QR_ECL.map((e) => (
              <option key={e} value={e}>{{ L: 'L（7%）', M: 'M（15%）', Q: 'Q（25%）', H: 'H（30%）' }[e]}</option>
            ))}
          </select>
        </Field>
        <Field label="白边（模块数）" htmlFor="insp-margin"><NumInput id="insp-margin" value={l.margin} min={0} max={4} digits={0} onChange={(v) => up((x) => ({ ...x, margin: Math.round(v) }), 'mg')} /></Field>
      </div>
      <div className="hint">前景和背景对比要明显（深色码、浅色底），否则手机可能扫不出来。</div>
    </>
  );
}

function MosaicProps({ l, up }: { l: MosaicLayer; up: Up }) {
  return (
    <>
      <div className="row2">
        <Field label="方式" htmlFor="insp-mmode">
          <select id="insp-mmode" value={l.mode} onChange={(e) => up((x) => ({ ...x, mode: e.target.value }), 'mm')}>
            <option value="pixelate">马赛克</option>
            <option value="blur">高斯模糊</option>
          </select>
        </Field>
        <Field label="强度 1~100" htmlFor="insp-strength"><NumInput id="insp-strength" value={l.strength} min={1} max={100} step={5} digits={0} onChange={(v) => up((x) => ({ ...x, strength: v }), 'ms')} /></Field>
      </div>
      <div className="hint">打码作用在原视频画面上（文字、贴纸等叠加层不受影响）。区域固定不跟踪物体，请覆盖住需要遮挡的整个范围。</div>
    </>
  );
}

function TextStyle(p: Props & { l: TextLayer; up: Up }) {
  const { l, up } = p;
  const font = (patch: Partial<TextLayer['font']>, key: string) => up((x) => ({ ...x, font: { ...x.font, ...patch } }), key);
  return (
    <div className="pnl">
      <div className="pnl-h">文字样式</div>
      <div className="row2">
        <Field label="字体" htmlFor="insp-family">
          <select id="insp-family" value={l.font.family} onChange={(e) => font({ family: e.target.value as any }, 'fam')}>
            <option value="Noto Sans SC">思源黑体</option>
            <option value="Noto Serif SC">思源宋体</option>
          </select>
        </Field>
        <Field label="字重" htmlFor="insp-weight">
          <select id="insp-weight" value={l.font.weight} onChange={(e) => font({ weight: Number(e.target.value) as any }, 'wt')}>
            <option value={400}>常规</option>
            <option value={500} disabled={l.font.family === 'Noto Serif SC'}>中等</option>
            <option value={700}>粗体</option>
          </select>
        </Field>
      </div>
      <div className="row3">
        <Field label="字号 %高" htmlFor="insp-size"><NumInput id="insp-size" value={l.font.size * 100} min={0.5} max={50} step={0.2} digits={1} onChange={(v) => font({ size: v / 100 }, 'sz')} /></Field>
        <Field label="行高" htmlFor="insp-lh"><NumInput id="insp-lh" value={l.font.line_height} min={0.8} max={3} step={0.05} onChange={(v) => font({ line_height: v }, 'lh')} /></Field>
        <Field label="对齐" htmlFor="insp-align">
          <select id="insp-align" value={l.font.align} onChange={(e) => font({ align: e.target.value as any }, 'al')}>
            <option value="left">左</option>
            <option value="center">中</option>
            <option value="right">右</option>
          </select>
        </Field>
      </div>
      <Field label="颜色" htmlFor="insp-color"><ColorInput id="insp-color" value={l.font.color} onChange={(c) => font({ color: c }, 'col')} alpha /></Field>
      <div className="style-row">
        <Toggle id="insp-stroke" label="描边" checked={l.stroke.enabled} onChange={(v) => up((x) => ({ ...x, stroke: { ...x.stroke, enabled: v } }), 'st')} />
        {l.stroke.enabled && (
          <>
            <ColorInput value={l.stroke.color} onChange={(c) => up((x) => ({ ...x, stroke: { ...x.stroke, color: c } }), 'stc')} alpha />
            <NumInput value={l.stroke.width * 100} min={0} max={50} step={1} digits={0} onChange={(v) => up((x) => ({ ...x, stroke: { ...x.stroke, width: v / 100 } }), 'stw')} />
          </>
        )}
      </div>
      <div className="style-row">
        <Toggle id="insp-shadow" label="阴影" checked={l.shadow.enabled} onChange={(v) => up((x) => ({ ...x, shadow: { ...x.shadow, enabled: v } }), 'sh')} />
        {l.shadow.enabled && <ColorInput value={l.shadow.color} onChange={(c) => up((x) => ({ ...x, shadow: { ...x.shadow, color: c } }), 'shc')} alpha />}
      </div>
      <div className="style-row">
        <Toggle id="insp-bg" label="底色块" checked={l.bg.enabled} onChange={(v) => up((x) => ({ ...x, bg: { ...x.bg, enabled: v } }), 'bg')} />
        {l.bg.enabled && <ColorInput value={l.bg.color} onChange={(c) => up((x) => ({ ...x, bg: { ...x.bg, color: c } }), 'bgc')} alpha />}
      </div>
      {l.bg.enabled && (
        <div className="row2">
          <Field label="内边距（×字号）"><NumInput value={l.bg.padding} min={0} max={2} step={0.05} onChange={(v) => up((x) => ({ ...x, bg: { ...x.bg, padding: v } }), 'bgp')} /></Field>
          <Field label="圆角（×字号）"><NumInput value={l.bg.radius} min={0} max={1} step={0.05} onChange={(v) => up((x) => ({ ...x, bg: { ...x.bg, radius: v } }), 'bgr')} /></Field>
        </div>
      )}
    </div>
  );
}

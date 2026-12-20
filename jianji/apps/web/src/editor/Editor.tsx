import { LIMITS, lintTemplate, parseImageRef, resolveImageSrc, type Layer, type SceneImage, type TemplateDoc } from '@zhenyin/engine';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { HttpError, editorApi, type AssetView, type RenderView } from '../api';
import { withBase } from '../base';
import { useAudioPreview } from './audioPreview';
import { createClock, useClockPlaying, useClockT } from './clock';
import { useDocHistory } from './history';
import { Inspector } from './Inspector';
import { LeftPanel, type AddKind } from './LeftPanel';
import {
  FPS, clamp, newAudioTrack, newId, newImageLayer, newMosaicLayer, newQrLayer, newShapeLayer, newStickerLayer, newTextLayer, snapT, timecode,
} from './model';
import { Stage } from './Stage';
import { Timeline } from './Timeline';

type SaveState = 'saved' | 'dirty' | 'saving' | 'conflict' | 'error';
type Modal =
  | { kind: 'publish-errors'; items: { message: string }[] }
  | { kind: 'preview'; render: RenderView | null; error?: string }
  | null;

/** 示例视频（= 模板底片）先在浏览器里查格式和大小（F3）：AVI / MKV 直接提示转成 MP4，超上限直接提示，不再传一半才失败 */
export function sampleFileError(f: { name: string; size: number }, maxMb: number): string {
  const ext = (f.name.split('.').pop() || '').toLowerCase();
  if (!['mp4', 'mov', 'webm', 'm4v'].includes(ext)) return `示例视频只支持 MP4 / MOV / WebM${ext ? `，「.${ext}」请先转成 MP4 再上传` : ''}`;
  if (maxMb > 0 && f.size > maxMb * 1048576) return `示例视频 ${(f.size / 1048576).toFixed(1)}MB，超过 ${maxMb}MB 上限，请压缩后再上传`;
  return '';
}

function pickFile(accept: string): Promise<File | null> {
  return new Promise((resolve) => {
    // 挂到文档上再触发，部分浏览器不允许游离的文件输入框弹出选择窗口
    const inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = accept;
    inp.style.display = 'none';
    document.body.appendChild(inp);
    const done = (f: File | null) => {
      inp.remove();
      resolve(f);
    };
    inp.onchange = () => done(inp.files?.[0] ?? null);
    inp.addEventListener('cancel', () => done(null));
    inp.click();
  });
}

export function Editor() {
  const { id = '' } = useParams();
  const api = useMemo(() => editorApi(id), [id]);
  const clock = useMemo(() => createClock(), []);
  const hist = useDocHistory();
  const { doc, docRef, commit } = hist;

  const [loadErr, setLoadErr] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [readOnly, setReadOnly] = useState(false);
  const [latestVersion, setLatestVersion] = useState<number | null>(null);
  // 调用方登记的回跳地址（签发编辑链接时的 return_url，服务端已按白名单校验）；本次会话刚发布的版本
  const [returnUrl, setReturnUrl] = useState<string | null>(null);
  const [justPublished, setJustPublished] = useState<number | null>(null);
  const [sample, setSample] = useState<AssetView | null>(null);
  const [maxSampleMb, setMaxSampleMb] = useState(0);
  const [assets, setAssets] = useState<AssetView[]>([]);
  const imageAssets = useMemo(() => assets.filter((a) => a.kind === 'image'), [assets]);
  const audioAssets = useMemo(() => assets.filter((a) => a.kind === 'audio'), [assets]);
  const [selected, setSelected] = useState<string | null>(null);
  const [testValues, setTestValues] = useState<Record<string, string>>({});
  const [mode, setMode] = useState<'data' | 'var'>('data');
  const [safeArea, setSafeArea] = useState(true);
  const [muted, setMuted] = useState(true);
  const [save, setSave] = useState<SaveState>('saved');
  const [saveMsg, setSaveMsg] = useState('');
  const [toastMsg, setToastMsg] = useState<string | null>(null);
  const [modal, setModal] = useState<Modal>(null);
  const [fontsReady, setFontsReady] = useState(0);
  const [fontsLoading, setFontsLoading] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [videoError, setVideoError] = useState(false);

  const videoRef = useRef<HTMLVideoElement | null>(null);
  const valuesRef = useRef<Record<string, string>>({});
  const imagesRef = useRef<Record<string, SceneImage | undefined>>({});
  const revRef = useRef(0);
  const savedRef = useRef<{ doc: TemplateDoc | null; name: string }>({ doc: null, name: '' });
  const nameRef = useRef('');
  nameRef.current = name;
  const savingRef = useRef<Promise<void> | null>(null);

  const toast = useCallback((m: string) => {
    setToastMsg(m);
    window.clearTimeout((toast as any)._t);
    (toast as any)._t = window.setTimeout(() => setToastMsg(null), 3200);
  }, []);

  // ---------- 加载 ----------
  useEffect(() => {
    (async () => {
      try {
        const r = await api.load();
        revRef.current = r.template.rev;
        savedRef.current = { doc: r.template.doc, name: r.template.name };
        hist.reset(r.template.doc);
        setName(r.template.name);
        setLatestVersion(r.template.latest_version);
        setSample(r.sample_video);
        setReadOnly(r.session.mode !== 'edit');
        setReturnUrl(r.session.return_url ?? null);
        setMaxSampleMb(r.limits?.max_sample_mb ?? 0);
        document.title = `${r.template.name} · 帧印编辑器`;
        let tv: Record<string, string> = {};
        try {
          tv = JSON.parse(localStorage.getItem(`zy_test_${id}`) ?? '{}');
        } catch {
          /* 隐私模式 */
        }
        for (const v of r.template.doc.variables) if (tv[v.key] === undefined) tv[v.key] = v.default ?? (v.type === 'text' ? v.label : '');
        setTestValues(tv);
        api.assets().then((a) => setAssets(a.data)).catch(() => {});
      } catch (e) {
        setLoadErr(e instanceof HttpError && e.status === 401 ? '编辑会话已失效，请重新打开平台提供的编辑链接。' : `加载失败：${(e as Error).message}`);
      }
    })();
  }, [api]);

  // 只在模板加载完成后才写回测试数据，避免首次渲染的空对象覆盖已保存的值
  useEffect(() => {
    if (!doc) return;
    try {
      localStorage.setItem(`zy_test_${id}`, JSON.stringify(testValues));
    } catch {
      /* 忽略 */
    }
  }, [testValues, id, !!doc]);

  // ---------- 渲染用的变量值与图片 ----------
  const values = useMemo(() => {
    const vals: Record<string, string> = {};
    for (const v of doc?.variables ?? []) vals[v.key] = mode === 'var' ? (v.type === 'text' ? `{{${v.key}}}` : '') : (testValues[v.key] ?? '');
    return vals;
  }, [doc?.variables, testValues, mode]);
  valuesRef.current = values;

  const imgCache = useRef(new Map<string, HTMLImageElement>());
  useEffect(() => {
    if (!doc) return;
    const urlOf = new Map(imageAssets.map((a) => [`asset:${a.id}`, a.url]));
    const next: Record<string, SceneImage | undefined> = {};
    for (const l of doc.layers) {
      if (l.type !== 'image') continue;
      const src = resolveImageSrc(l.src, valuesRef.current);
      const ref = src ? parseImageRef(src) : null;
      const url = ref?.kind === 'asset' ? urlOf.get(src) : undefined;
      if (!url) continue;
      let im = imgCache.current.get(url);
      if (!im) {
        im = new Image();
        im.src = url;
        imgCache.current.set(url, im);
        im.onload = () => setFontsReady((x) => x + 1);
      }
      if (im.complete && im.naturalWidth) next[l.id] = { img: im, width: im.naturalWidth, height: im.naturalHeight };
    }
    imagesRef.current = next;
  }, [doc, testValues, mode, imageAssets, fontsReady]);

  // ---------- 字体：只加载模板用到的字重 ----------
  useEffect(() => {
    if (!doc || !document.fonts) return;
    const faces = new Set<string>(['700 16px "Noto Sans SC"']);
    for (const l of doc.layers) if (l.type === 'text') faces.add(`${l.font.weight} 16px "${l.font.family}"`);
    const pending = [...faces].filter((f) => !document.fonts.check(f, '帧'));
    if (!pending.length) return;
    setFontsLoading(true);
    Promise.all(pending.map((f) => document.fonts.load(f, '帧印Aa1'))).finally(() => {
      setFontsLoading(false);
      setFontsReady((x) => x + 1);
    });
  }, [doc]);

  // ---------- 自动保存（乐观锁） ----------
  const doSave = useCallback(async (): Promise<void> => {
    if (savingRef.current) {
      await savingRef.current;
    }
    const d = docRef.current;
    const n = nameRef.current;
    if (!d || (d === savedRef.current.doc && n === savedRef.current.name)) return;
    setSave('saving');
    const job = (async () => {
      try {
        const r = await api.save(d, revRef.current, n.trim() || '未命名模板');
        revRef.current = r.rev;
        savedRef.current = { doc: d, name: n };
        setSave(docRef.current === d && nameRef.current === n ? 'saved' : 'dirty');
      } catch (e) {
        if (e instanceof HttpError && e.status === 409) setSave('conflict');
        else {
          setSave('error');
          setSaveMsg((e as Error).message);
        }
      }
    })();
    savingRef.current = job;
    await job;
    savingRef.current = null;
  }, [api]);

  useEffect(() => {
    if (!doc || readOnly || save === 'conflict') return;
    if (doc === savedRef.current.doc && name === savedRef.current.name) return;
    setSave('dirty');
    const h = window.setTimeout(() => void doSave(), 800);
    return () => window.clearTimeout(h);
  }, [doc, name]);

  useEffect(() => {
    const h = (e: BeforeUnloadEvent) => {
      if (save === 'dirty' || save === 'saving') {
        e.preventDefault();
        e.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', h);
    return () => window.removeEventListener('beforeunload', h);
  }, [save]);

  const overwrite = async () => {
    const r = await api.load();
    revRef.current = r.template.rev;
    savedRef.current = { doc: null, name: '' };
    setSave('dirty');
    await doSave();
    toast('已用当前版本覆盖');
  };

  // ---------- 播放控制 ----------
  const playing = useClockPlaying(clock);
  const seek = useCallback(
    (t: number) => {
      clock.setPlaying(false);
      const D = docRef.current?.canvas.ref_duration ?? 10;
      clock.set(clamp(t, 0, D));
    },
    [clock],
  );
  // 自动化测试用：跳到指定时间（只暴露只读能力）
  useEffect(() => {
    (window as any).__zyEditor = { seek, time: () => clock.t, fontsLoading: () => fontsLoading };
  }, [seek, clock, fontsLoading]);
  useEffect(() => {
    const v = videoRef.current;
    if (!v) return;
    const sync = () => {
      if (!clock.playing && Math.abs(v.currentTime - clock.t) > 0.001) v.currentTime = clock.t;
    };
    return clock.subscribe(sync);
  }, [clock, sample]);
  useEffect(() => {
    const v = videoRef.current;
    if (!v) return;
    if (playing) {
      if (Math.abs(v.currentTime - clock.t) > 0.05) v.currentTime = clock.t;
      v.play().catch(() => {});
    } else v.pause();
  }, [playing, sample]);

  // ---------- 音频：预览地址与试听 ----------
  const audioUrl = useCallback(
    (src: string): string | null => {
      const s = src.trim();
      const lib = /^lib:([a-z0-9_]{1,32})$/.exec(s);
      if (lib) return withBase(`/lib/${lib[1]}.wav`);
      const m = /^\{\{([a-z][a-z0-9_]{0,31})\}\}$/.exec(s);
      if (m) {
        const v = valuesRef.current[m[1]];
        return v && !v.startsWith('{{') ? audioUrl(v) : null;
      }
      if (s.startsWith('asset:')) return audioAssets.find((a) => `asset:${a.id}` === s)?.url ?? null;
      // 外部 URL 受页面安全策略限制不在编辑器里播放，出片时由服务端下载
      return null;
    },
    [audioAssets],
  );
  useAudioPreview({ clock, docRef, valuesRef, urlOf: audioUrl, muted, videoRef });

  // ---------- 图层操作 ----------
  const addLayer = (l: Layer) => {
    commit((d) => ({ ...d, layers: [...d.layers, l] }));
    setSelected(l.id);
  };
  const add = (kind: AddKind) => {
    const d0 = docRef.current!;
    const t = clock.t;
    switch (kind) {
      case 'text': return addLayer(newTextLayer(d0, t));
      case 'image': {
        const imgVar = d0.variables.find((v) => v.type === 'image');
        return addLayer(newImageLayer(d0, t, imgVar ? `{{${imgVar.key}}}` : ''));
      }
      case 'shape': return addLayer(newShapeLayer(d0, t));
      case 'sticker': return addLayer(newStickerLayer(d0, t));
      case 'qrcode': return addLayer(newQrLayer(d0, t));
      case 'mosaic': return addLayer(newMosaicLayer(d0, t));
      case 'audio': {
        if (d0.audio.tracks.length >= LIMITS.audioTracks) {
          toast(`音频轨最多 ${LIMITS.audioTracks} 条`);
          return;
        }
        const a = newAudioTrack(d0, 'lib:bgm_bright');
        commit((d) => ({ ...d, audio: { ...d.audio, tracks: [...d.audio.tracks, a] } }));
        setSelected(a.id);
        if (muted) toast('已添加背景音乐轨。勾选画面下方的「声音」后播放即可试听');
      }
    }
  };
  const del = (lid: string) => {
    commit((d) => ({ ...d, layers: d.layers.filter((l) => l.id !== lid), audio: { ...d.audio, tracks: d.audio.tracks.filter((a) => a.id !== lid) } }));
    setSelected(null);
  };
  const dup = (lid: string) => {
    const d0 = docRef.current!;
    const src = d0.layers.find((l) => l.id === lid);
    if (!src) return;
    const nl = { ...(structuredClone(src) as Layer), id: newId(d0), name: `${src.name} 副本`.slice(0, 60), x: clamp(src.x + 0.03, 0, 1), y: clamp(src.y + 0.03, 0, 1) };
    commit((d) => ({ ...d, layers: [...d.layers, nl] }));
    setSelected(nl.id);
  };
  const moveLayer = (lid: string, dir: 1 | -1) =>
    commit((d) => {
      const i = d.layers.findIndex((l) => l.id === lid);
      const j = i + dir;
      if (i < 0 || j < 0 || j >= d.layers.length) return d;
      const layers = [...d.layers];
      [layers[i], layers[j]] = [layers[j], layers[i]];
      return { ...d, layers };
    });
  const previewAnim = (l: Layer, which: 'enter' | 'exit') => {
    const t = which === 'enter' ? Math.max(0, l.time.in - 0.2) : Math.max(l.time.in, l.time.out - l.exit.dur - 0.4);
    seek(t);
    clock.setPlaying(true);
  };

  // ---------- 键盘 ----------
  useEffect(() => {
    const h = (e: KeyboardEvent) => {
      const tag = (e.target as HTMLElement).tagName;
      const inField = /INPUT|TEXTAREA|SELECT/.test(tag);
      const mod = e.ctrlKey || e.metaKey;
      if (mod && e.key.toLowerCase() === 'z' && !inField) {
        e.preventDefault();
        if (e.shiftKey) hist.redo();
        else hist.undo();
        return;
      }
      if (mod && e.key.toLowerCase() === 'y' && !inField) {
        e.preventDefault();
        hist.redo();
        return;
      }
      if (mod && e.key.toLowerCase() === 's') {
        e.preventDefault();
        void doSave();
        return;
      }
      if (inField) return;
      if (e.code === 'Space') {
        e.preventDefault();
        clock.setPlaying(!clock.playing);
      } else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
        e.preventDefault();
        const step = (e.shiftKey ? 1 : 1 / FPS) * (e.key === 'ArrowLeft' ? -1 : 1);
        seek(snapT(clock.t + step));
      } else if ((e.key === 'Delete' || e.key === 'Backspace') && selected && !readOnly) {
        e.preventDefault();
        del(selected);
      } else if (mod && e.key.toLowerCase() === 'd' && selected && !readOnly) {
        e.preventDefault();
        dup(selected);
      } else if (e.key === 'Escape') setSelected(null);
    };
    window.addEventListener('keydown', h);
    return () => window.removeEventListener('keydown', h);
  }, [selected, readOnly, doSave]);

  // ---------- 上传 ----------
  const uploadImage = async (): Promise<AssetView | null> => {
    const f = await pickFile('image/png,image/jpeg,image/webp');
    if (!f) return null;
    setBusy('上传图片中…');
    try {
      const a = await api.upload(f, 'image');
      setAssets((xs) => [a, ...xs]);
      toast('图片已上传');
      return a;
    } catch (e) {
      toast(`上传失败：${(e as Error).message}`);
      return null;
    } finally {
      setBusy(null);
    }
  };
  const uploadAudio = async (): Promise<AssetView | null> => {
    const f = await pickFile('audio/mpeg,audio/wav,audio/x-wav,audio/mp4,audio/aac,audio/ogg,audio/flac,.mp3,.wav,.m4a,.aac,.ogg,.flac');
    if (!f) return null;
    setBusy('上传并解析音频…');
    try {
      const a = await api.upload(f, 'audio');
      setAssets((xs) => [a, ...xs]);
      toast(`音频已上传：${a.duration?.toFixed(1)} 秒`);
      return a;
    } catch (e) {
      toast(`上传失败：${(e as Error).message}`);
      return null;
    } finally {
      setBusy(null);
    }
  };
  const uploadSample = async () => {
    const f = await pickFile('video/mp4,video/quicktime,video/webm');
    if (!f) return;
    const bad = sampleFileError(f, maxSampleMb);
    if (bad) {
      toast(bad);
      return;
    }
    setBusy('上传并解析示例视频…');
    try {
      const a = await api.upload(f, 'sample');
      setSample(a);
      if (a.duration) commit((d) => ({ ...d, canvas: { ...d.canvas, ref_duration: Math.round(a.duration! * 1000) / 1000 } }));
      toast(`示例视频已更新：${a.width}×${a.height}，${a.duration?.toFixed(2)} 秒`);
    } catch (e) {
      toast(`上传失败：${(e as Error).message}`);
    } finally {
      setBusy(null);
    }
  };

  // ---------- 发布与试渲染 ----------
  const publishNow = async () => {
    const d = docRef.current!;
    const lint = lintTemplate(d);
    if (lint.errors.length) {
      setModal({ kind: 'publish-errors', items: lint.errors });
      return;
    }
    setBusy('发布中…');
    try {
      await doSave();
      if (savedRef.current.doc !== docRef.current) await doSave();
      const r = await api.publish(revRef.current);
      setLatestVersion(r.version);
      setJustPublished(r.version);
      toast(`已发布 v${r.version}。未指定版本的 API 调用从现在起使用 v${r.version}${r.warnings.length ? `（${r.warnings.length} 条提示）` : ''}`);
    } catch (e) {
      if (e instanceof HttpError && e.status === 422 && Array.isArray(e.details)) setModal({ kind: 'publish-errors', items: e.details });
      else toast(`发布失败：${(e as Error).message}`);
    } finally {
      setBusy(null);
    }
  };

  // 回到调用方页面：带上模板 id 与刚发布的版本，调用方据此直接同步。编辑器在新标签页打开（CSP frame-ancestors 'none'），这里整页跳转
  const goBack = () => {
    if (!returnUrl) return;
    if (savedRef.current.doc !== docRef.current && !window.confirm('还有未保存的修改，确定离开吗？（已发布的版本不受影响）')) return;
    try {
      const u = new URL(returnUrl);
      if (u.protocol !== 'https:' && u.protocol !== 'http:') return;
      u.searchParams.set('zy_template', id);
      const v = justPublished ?? latestVersion;
      if (v) u.searchParams.set('zy_version', String(v));
      window.location.assign(u.toString());
    } catch {
      toast('返回地址无效');
    }
  };

  const pollRef = useRef(0);
  const tryRender = async () => {
    if (!sample) {
      toast('请先上传示例视频');
      return;
    }
    const d = docRef.current!;
    const vals: Record<string, string> = {};
    for (const v of d.variables) vals[v.key] = testValues[v.key] ?? '';
    const start = Math.max(0, Math.min(clock.t, d.canvas.ref_duration - 3));
    setModal({ kind: 'preview', render: null });
    try {
      let r = await api.preview(d, vals, start, 3);
      setModal({ kind: 'preview', render: r });
      const my = ++pollRef.current;
      while (r.status === 'queued' || r.status === 'running') {
        await new Promise((res) => setTimeout(res, 1200));
        if (pollRef.current !== my) return;
        r = await api.render(r.id);
        setModal((m) => (m?.kind === 'preview' ? { kind: 'preview', render: r } : m));
      }
    } catch (e) {
      setModal({ kind: 'preview', render: null, error: (e as Error).message });
    }
  };

  if (loadErr) return <div className="ed-error"><h2>无法打开编辑器</h2><p>{loadErr}</p></div>;
  if (!doc) return <div className="ed-error"><p>加载中…</p></div>;

  return (
    <div className="editor" data-testid="editor">
      <header className="ed-top">
        <span className="ed-logo">帧印</span>
        <input className="ed-name" data-testid="tpl-name" value={name} maxLength={80} disabled={readOnly} onChange={(e) => setName(e.target.value)} aria-label="模板名称" />
        <span className="ed-ver" data-testid="ver-tag">{latestVersion ? `已发布 v${latestVersion}` : '未发布'}</span>
        <SaveBadge state={readOnly ? 'readonly' : save} msg={saveMsg} />
        {fontsLoading && <span className="ed-ver">字体加载中…</span>}
        <span className="sp" />
        <div className="seg" role="group" aria-label="预览内容">
          <button className={mode === 'data' ? 'on' : ''} onClick={() => setMode('data')}>测试数据</button>
          <button className={mode === 'var' ? 'on' : ''} onClick={() => setMode('var')}>变量名</button>
        </div>
        <button className="ebtn ghost" disabled={!hist.canUndo || readOnly} onClick={hist.undo} title="撤销 Ctrl+Z">撤销</button>
        <button className="ebtn ghost" disabled={!hist.canRedo || readOnly} onClick={hist.redo} title="重做 Ctrl+Shift+Z">重做</button>
        <button className="ebtn" disabled={readOnly} onClick={uploadSample}>示例视频</button>
        <button className="ebtn" data-testid="btn-preview" onClick={tryRender}>试渲染</button>
        <button className="ebtn pri" data-testid="btn-publish" disabled={readOnly || !!busy} onClick={publishNow}>发布 v{(latestVersion ?? 0) + 1}</button>
        {returnUrl && (
          <button className="ebtn" data-testid="btn-return" disabled={!!busy} onClick={goBack} title="回到发起编辑的平台页面">
            {justPublished ? `完成，返回平台（v${justPublished}）` : '返回平台'}
          </button>
        )}
      </header>

      {returnUrl && justPublished && (
        <div className="banner" data-testid="publish-return-banner">
          已发布 v{justPublished}。回到平台页面点「同步版本」即可读取这一版的变量。
          <button className="ebtn sm" onClick={goBack}>返回平台</button>
        </div>
      )}

      {save === 'conflict' && (
        <div className="banner">
          模板已在其他窗口或其他人那里被修改，你的更改还没有保存。
          <button className="ebtn sm" onClick={() => location.reload()}>放弃我的更改并加载最新</button>
          <button className="ebtn sm danger" onClick={overwrite}>用我的版本覆盖</button>
        </div>
      )}

      <LeftPanel
        doc={doc}
        commit={commit}
        testValues={testValues}
        setTestValue={(k, v) => setTestValues((x) => ({ ...x, [k]: v }))}
        imageAssets={imageAssets}
        audioAssets={audioAssets}
        onUploadImage={uploadImage}
        onUploadAudio={uploadAudio}
        selected={selected}
        onSelect={setSelected}
        onAdd={add}
        readOnly={readOnly}
        toast={toast}
      />

      <main className="ed-stage">
        <Stage
          doc={doc}
          docRef={docRef}
          clock={clock}
          videoRef={videoRef}
          hasVideo={!!sample && !videoError}
          valuesRef={valuesRef}
          imagesRef={imagesRef}
          selected={selected}
          onSelect={setSelected}
          commit={commit}
          safeArea={safeArea}
          readOnly={readOnly}
        />
        {sample && (
          <video
            ref={videoRef}
            src={sample.url}
            muted={muted}
            playsInline
            preload="auto"
            style={{ display: 'none' }}
            onLoadedData={() => setVideoError(false)}
            onError={() => {
              setVideoError(true);
              toast('当前浏览器无法解码示例视频（常见于 HEVC/H.265），预览不显示画面，不影响正式出片。可换成 H.264 编码的 MP4。');
            }}
            onEnded={() => {
              if (clock.playing) {
                clock.set(0);
                videoRef.current!.currentTime = 0;
                videoRef.current!.play().catch(() => {});
              }
            }}
          />
        )}
        <Controls clock={clock} seek={seek} duration={doc.canvas.ref_duration} safeArea={safeArea} setSafeArea={setSafeArea} muted={muted} setMuted={setMuted} hasVideo={!!sample} />
      </main>

      <Inspector
        doc={doc}
        selected={selected}
        commit={commit}
        values={values}
        fontsReady={fontsReady}
        imageAssets={imageAssets}
        audioAssets={audioAssets}
        onUploadImage={uploadImage}
        onUploadAudio={uploadAudio}
        onUploadSample={uploadSample}
        audioUrl={audioUrl}
        sample={sample}
        readOnly={readOnly}
        onPreviewAnim={previewAnim}
        onDelete={del}
        onDuplicate={dup}
        onMove={moveLayer}
      />

      <div className="ed-tl">
        <Timeline doc={doc} clock={clock} selected={selected} onSelect={setSelected} commit={commit} readOnly={readOnly} onSeek={seek} audioUrl={audioUrl} values={values} />
      </div>

      {busy && <div className="busy">{busy}</div>}
      {toastMsg && <div className="toast" role="status">{toastMsg}</div>}
      {modal && <ModalView modal={modal} onClose={() => { pollRef.current++; setModal(null); }} />}
    </div>
  );
}

function SaveBadge({ state, msg }: { state: SaveState | 'readonly'; msg: string }) {
  const text = { saved: '已自动保存', dirty: '有未保存的更改', saving: '保存中…', conflict: '保存冲突', error: `保存失败${msg ? `：${msg}` : ''}`, readonly: '只读模式' }[state];
  return (
    <span className={`ed-status ${state}`} data-testid="save-status">
      <i />
      {text}
    </span>
  );
}

function Controls(p: { clock: ReturnType<typeof createClock>; seek: (t: number) => void; duration: number; safeArea: boolean; setSafeArea: (v: boolean) => void; muted: boolean; setMuted: (v: boolean) => void; hasVideo: boolean }) {
  const t = useClockT(p.clock);
  const playing = useClockPlaying(p.clock);
  return (
    <div className="ctrl">
      <button className="ibtn" title="上一帧 ←" onClick={() => p.seek(snapT(t - 1 / FPS))}>⏮</button>
      <button className="ibtn" title="播放 / 暂停 空格" data-testid="btn-play" onClick={() => p.clock.setPlaying(!playing)}>{playing ? '⏸' : '▶'}</button>
      <button className="ibtn" title="下一帧 →" onClick={() => p.seek(snapT(t + 1 / FPS))}>⏭</button>
      <span className="tc" data-testid="timecode">{timecode(t)}</span>
      <span className="tc dim">帧 {Math.round(t * FPS)} / {Math.round(p.duration * FPS)}</span>
      <span className="sp" />
      <label className="toggle" title="播放时试听原视频声音、音频轨和音效">
        <input type="checkbox" data-testid="sound-toggle" checked={!p.muted} onChange={(e) => p.setMuted(!e.target.checked)} /> 声音
      </label>
      <label className="toggle">
        <input type="checkbox" checked={p.safeArea} onChange={(e) => p.setSafeArea(e.target.checked)} /> 安全区
      </label>
    </div>
  );
}

function ModalView({ modal, onClose }: { modal: NonNullable<Modal>; onClose: () => void }) {
  return (
    <div className="modal-bg" onClick={onClose}>
      <div className="modal" onClick={(e) => e.stopPropagation()} role="dialog" aria-modal="true">
        {modal.kind === 'publish-errors' && (
          <>
            <h3>模板还有问题，暂时不能发布</h3>
            <ul>
              {modal.items.map((it, i) => (
                <li key={i}>{it.message}</li>
              ))}
            </ul>
          </>
        )}
        {modal.kind === 'preview' && (
          <>
            <h3>试渲染（当前位置起 3 秒，服务端真实出片）</h3>
            {modal.error && <p className="err">{modal.error}</p>}
            {!modal.error && !modal.render && <p>提交中…</p>}
            {modal.render && (modal.render.status === 'queued' || modal.render.status === 'running') && (
              <div className="progress">
                <div style={{ width: `${Math.round(modal.render.progress * 100)}%` }} />
                <span>{modal.render.status === 'queued' ? '排队中…' : `渲染中 ${Math.round(modal.render.progress * 100)}%`}</span>
              </div>
            )}
            {modal.render?.status === 'failed' && <p className="err">渲染失败：{modal.render.error?.message}</p>}
            {modal.render?.status === 'succeeded' && modal.render.output && (
              <video data-testid="preview-video" src={modal.render.output.url} controls autoPlay muted playsInline className="preview-video" />
            )}
          </>
        )}
        <div className="modal-actions">
          <button className="ebtn" onClick={onClose}>关闭</button>
        </div>
      </div>
    </div>
  );
}

import { useCallback, useEffect, useMemo, useState } from 'react';
import { HttpError, v1Api, type AssetView, type RenderView } from '../api';

const STATUS: Record<string, string> = { queued: '排队中', running: '渲染中', succeeded: '成功', failed: '失败', canceled: '已取消' };

function readKey(): string {
  try {
    return localStorage.getItem('zy_api_key') ?? '';
  } catch {
    return '';
  }
}

function fmtSize(n?: number | null) {
  if (!n) return '-';
  return n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.round(n / 1024)} KB`;
}

export function Console() {
  const [key, setKey] = useState(readKey);
  const [keyDraft, setKeyDraft] = useState(readKey);
  const api = useMemo(() => v1Api(key), [key]);
  const [templates, setTemplates] = useState<any[]>([]);
  const [assets, setAssets] = useState<AssetView[]>([]);
  const [renders, setRenders] = useState<RenderView[]>([]);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [playing, setPlaying] = useState<string | null>(null);

  const refresh = useCallback(async () => {
    if (!key) return;
    try {
      const [t, a, r] = await Promise.all([api.templates(), api.assets(), api.renders()]);
      setTemplates(t.data);
      setAssets(a.data);
      setRenders(r.data);
      setErr(null);
    } catch (e) {
      setErr(e instanceof HttpError && e.status === 401 ? 'API Key 无效，请检查' : (e as Error).message);
    }
  }, [api, key]);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  const active = renders.some((r) => r.status === 'queued' || r.status === 'running');
  useEffect(() => {
    if (!active) return;
    const h = setInterval(async () => {
      try {
        setRenders((await api.renders()).data);
      } catch {
        /* 下次再试 */
      }
    }, 2000);
    return () => clearInterval(h);
  }, [active, api]);

  const flash = (m: string) => {
    setMsg(m);
    setTimeout(() => setMsg(null), 3500);
  };

  const saveKey = () => {
    try {
      localStorage.setItem('zy_api_key', keyDraft.trim());
    } catch {
      /* 隐私模式 */
    }
    setKey(keyDraft.trim());
  };

  return (
    <div className="console">
      <header className="c-head">
        <div>
          <div className="c-brand">帧印 · 开发者控制台</div>
          <div className="c-sub">模板化视频叠加服务。此页面用于联调和演示；正式接入请直接调用 API。</div>
        </div>
        <div className="c-key">
          <label htmlFor="apikey">API Key</label>
          <input id="apikey" type="password" value={keyDraft} placeholder="zy_live_..." onChange={(e) => setKeyDraft(e.target.value)} autoComplete="off" />
          <button className="cbtn pri" onClick={saveKey}>使用</button>
        </div>
      </header>
      {err && <div className="c-err">{err}</div>}
      {msg && <div className="c-msg" role="status">{msg}</div>}
      {!key ? (
        <section className="c-card">
          <h2>开始</h2>
          <p>在右上角填入 API Key。API Key 由管理员在服务器上执行命令创建：</p>
          <pre className="c-code">docker compose exec app node dist/main.cjs cli create-tenant --name 你的平台</pre>
        </section>
      ) : (
        <div className="c-grid">
          <TemplatesCard api={api} templates={templates} refresh={refresh} flash={flash} />
          <AssetsCard api={api} assets={assets} refresh={refresh} flash={flash} />
          <RenderForm api={api} templates={templates} assets={assets} refresh={refresh} flash={flash} />
          <RendersCard api={api} renders={renders} refresh={refresh} playing={playing} setPlaying={setPlaying} />
          <ApiCard />
        </div>
      )}
    </div>
  );
}

type Api = ReturnType<typeof v1Api>;

function TemplatesCard({ api, templates, refresh, flash }: { api: Api; templates: any[]; refresh: () => void; flash: (m: string) => void }) {
  const [name, setName] = useState('');
  const [aspect, setAspect] = useState('16:9');
  const [policy, setPolicy] = useState('reject');
  const open = async (id: string) => {
    const w = window.open('', '_blank');
    try {
      const l = await api.editorLink(id);
      if (w) w.location.href = l.url;
      else location.href = l.url;
    } catch (e) {
      w?.close();
      flash((e as Error).message);
    }
  };
  return (
    <section className="c-card span2">
      <h2>模板</h2>
      <form
        className="c-row"
        onSubmit={async (e) => {
          e.preventDefault();
          try {
            const t = await api.createTemplate(name.trim() || '未命名模板', aspect, policy);
            flash(`已创建模板 ${t.id}`);
            setName('');
            refresh();
            const w = window.open(t.editor_url, '_blank');
            if (!w) location.href = t.editor_url;
          } catch (er) {
            flash((er as Error).message);
          }
        }}
      >
        <input id="new-tpl-name" placeholder="模板名称" value={name} maxLength={80} onChange={(e) => setName(e.target.value)} />
        <select id="new-tpl-aspect" value={aspect} onChange={(e) => setAspect(e.target.value)} aria-label="比例">
          {['16:9', '9:16', '1:1', '4:3', '3:4'].map((a) => (
            <option key={a}>{a}</option>
          ))}
        </select>
        <select id="new-tpl-policy" value={policy} onChange={(e) => setPolicy(e.target.value)} aria-label="比例不符策略">
          <option value="reject">比例不符报错</option>
          <option value="pad">加黑边</option>
          <option value="crop">居中裁切</option>
        </select>
        <button className="cbtn pri" type="submit">新建并打开编辑器</button>
      </form>
      <div className="c-table">
        <table>
          <thead>
            <tr><th>名称</th><th>ID</th><th>比例</th><th>已发布</th><th>变量</th><th>更新时间</th><th /></tr>
          </thead>
          <tbody>
            {templates.length === 0 && <tr><td colSpan={7} className="dim">还没有模板</td></tr>}
            {templates.map((t) => (
              <tr key={t.id}>
                <td>{t.name}</td>
                <td className="mono">{t.id}</td>
                <td>{t.aspect}</td>
                <td>{t.latest_version ? `v${t.latest_version}` : <span className="dim">未发布</span>}</td>
                <td className="mono small">{t.variables ? t.variables.map((v: any) => v.key).join(', ') || '-' : '-'}</td>
                <td>{new Date(t.updated_at).toLocaleString()}</td>
                <td className="actions">
                  <button className="cbtn" onClick={() => open(t.id)}>编辑</button>
                  <button
                    className="cbtn ghost"
                    onClick={async () => {
                      await api.deleteTemplate(t.id).catch((e) => flash(e.message));
                      refresh();
                    }}
                  >
                    删除
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}

function AssetsCard({ api, assets, refresh, flash }: { api: Api; assets: AssetView[]; refresh: () => void; flash: (m: string) => void }) {
  const [uploading, setUploading] = useState(false);
  return (
    <section className="c-card">
      <h2>素材</h2>
      <p className="dim">上传底片视频或图片，出片时用 <code>asset_id</code> / <code>asset:ID</code> 引用。</p>
      <label className="cbtn upload">
        {uploading ? '上传中…' : '上传视频或图片'}
        <input
          type="file"
          accept="video/mp4,video/quicktime,video/webm,image/png,image/jpeg,image/webp"
          hidden
          disabled={uploading}
          onChange={async (e) => {
            const f = e.target.files?.[0];
            e.target.value = '';
            if (!f) return;
            setUploading(true);
            try {
              const a = await api.upload(f);
              flash(`已上传 ${a.kind === 'video' ? '视频' : '图片'} ${a.id}`);
              refresh();
            } catch (er) {
              flash((er as Error).message);
            } finally {
              setUploading(false);
            }
          }}
        />
      </label>
      <ul className="c-list">
        {assets.slice(0, 12).map((a) => (
          <li key={a.id}>
            <span className={`pill ${a.kind}`}>{a.kind === 'video' ? '视频' : '图片'}</span>
            <span className="mono small">{a.id}</span>
            <span className="dim small">
              {a.width}×{a.height}
              {a.duration ? ` · ${a.duration.toFixed(1)}s` : ''} · {fmtSize(a.size_bytes)}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}

function RenderForm({ api, templates, assets, refresh, flash }: { api: Api; templates: any[]; assets: AssetView[]; refresh: () => void; flash: (m: string) => void }) {
  const published = templates.filter((t) => t.latest_version);
  const [tid, setTid] = useState('');
  const [vals, setVals] = useState<Record<string, string>>({});
  const [src, setSrc] = useState('');
  const [url, setUrl] = useState('');
  const [quality, setQuality] = useState('medium');
  const [callback, setCallback] = useState('');
  const tpl = published.find((t) => t.id === tid) ?? published[0];
  const videos = assets.filter((a) => a.kind === 'video');
  const images = assets.filter((a) => a.kind === 'image');
  return (
    <section className="c-card">
      <h2>出片</h2>
      {!tpl ? (
        <p className="dim">先在编辑器里发布一个模板。</p>
      ) : (
        <form
          className="c-form"
          onSubmit={async (e) => {
            e.preventDefault();
            const body: any = {
              template_id: tpl.id,
              source: url.trim() ? { video_url: url.trim() } : { asset_id: src || videos[0]?.id },
              variables: vals,
              output: { quality },
            };
            if (callback.trim()) body.callback_url = callback.trim();
            try {
              const r = await api.createRender(body, `console-${Date.now()}-${Math.random().toString(36).slice(2)}`);
              flash(r.cached ? `命中缓存，直接返回成片 ${r.id}` : `已提交 ${r.id}`);
              refresh();
            } catch (er) {
              flash((er as Error).message);
            }
          }}
        >
          <label>模板<select value={tpl.id} onChange={(e) => { setTid(e.target.value); setVals({}); }}>
            {published.map((t) => <option key={t.id} value={t.id}>{t.name}（v{t.latest_version}）</option>)}
          </select></label>
          {(tpl.variables ?? []).map((v: any) => (
            <label key={v.key}>
              {v.label} <code>{v.key}</code>{v.required ? ' *' : ''}
              {v.type === 'image' ? (
                <select value={vals[v.key] ?? ''} onChange={(e) => setVals({ ...vals, [v.key]: e.target.value })}>
                  <option value="">{v.required ? '请选择图片' : '（默认）'}</option>
                  {images.map((a) => <option key={a.id} value={`asset:${a.id}`}>{a.original_name || a.id}</option>)}
                </select>
              ) : (
                <input value={vals[v.key] ?? ''} maxLength={1000} placeholder={v.default ?? ''} onChange={(e) => setVals({ ...vals, [v.key]: e.target.value })} />
              )}
            </label>
          ))}
          <label>底片视频<select value={src} onChange={(e) => setSrc(e.target.value)} disabled={!!url.trim()}>
            {videos.length === 0 && <option value="">（请先上传视频）</option>}
            {videos.map((a) => <option key={a.id} value={a.id}>{a.original_name || a.id}（{a.width}×{a.height}）</option>)}
          </select></label>
          <label>或底片 URL<input value={url} placeholder="https://..." onChange={(e) => setUrl(e.target.value)} /></label>
          <div className="c-row">
            <label>画质<select value={quality} onChange={(e) => setQuality(e.target.value)}>
              <option value="high">高</option><option value="medium">中</option><option value="low">低</option>
            </select></label>
            <label>回调地址（可选）<input value={callback} placeholder="https://..." onChange={(e) => setCallback(e.target.value)} /></label>
          </div>
          <button className="cbtn pri" type="submit">提交渲染</button>
        </form>
      )}
    </section>
  );
}

function RendersCard({ api, renders, refresh, playing, setPlaying }: { api: Api; renders: RenderView[]; refresh: () => void; playing: string | null; setPlaying: (id: string | null) => void }) {
  return (
    <section className="c-card span2">
      <h2>渲染任务</h2>
      <div className="c-table">
        <table>
          <thead>
            <tr><th>任务</th><th>状态</th><th>进度</th><th>成片</th><th>创建时间</th><th /></tr>
          </thead>
          <tbody>
            {renders.length === 0 && <tr><td colSpan={6} className="dim">还没有任务</td></tr>}
            {renders.map((r) => (
              <tr key={r.id}>
                <td className="mono small">{r.id}{r.cached && <span className="pill">缓存</span>}</td>
                <td>
                  <span className={`pill st-${r.status}`}>{STATUS[r.status]}</span>
                  {r.error && <div className="err small">{r.error.message}</div>}
                  {r.warnings?.map((w, i) => <div key={i} className="dim small">{w.message}</div>)}
                </td>
                <td>
                  <div className="bar"><div style={{ width: `${Math.round(r.progress * 100)}%` }} /></div>
                </td>
                <td className="small">{r.output ? `${r.output.width}×${r.output.height} · ${r.output.duration}s · ${fmtSize(r.output.size_bytes)}` : '-'}</td>
                <td className="small">{new Date(r.created_at).toLocaleString()}</td>
                <td className="actions">
                  {r.output && <button className="cbtn" onClick={() => setPlaying(playing === r.id ? null : r.id)}>{playing === r.id ? '收起' : '播放'}</button>}
                  {r.output && <a className="cbtn ghost" href={r.output.url} target="_blank" rel="noreferrer">下载</a>}
                  {(r.status === 'queued' || r.status === 'running') && <button className="cbtn ghost" onClick={async () => { await api.cancel(r.id).catch(() => {}); refresh(); }}>取消</button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {playing && renders.find((r) => r.id === playing)?.output && (
        <video className="c-video" src={renders.find((r) => r.id === playing)!.output!.url} controls autoPlay playsInline />
      )}
    </section>
  );
}

function ApiCard() {
  const base = location.origin;
  return (
    <section className="c-card span2">
      <h2>API 速查</h2>
      <pre className="c-code">{`# 1. 新建模板，返回 editor_url（短期有效的编辑链接）
curl -X POST ${base}/v1/templates -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \\
  -d '{"name":"双十一促销","aspect":"16:9"}'

# 2. 设计者打开 editor_url 编辑并发布后，查看变量说明
curl ${base}/v1/templates/$TPL -H "Authorization: Bearer $KEY"

# 3. 出片（Idempotency-Key 防重复）
curl -X POST ${base}/v1/renders -H "Authorization: Bearer $KEY" -H "Idempotency-Key: order-1001" \\
  -H "Content-Type: application/json" -d '{
  "template_id": "'$TPL'",
  "source": {"video_url": "https://your.cdn/a.mp4"},
  "variables": {"title": "双十一 限时首发", "price": "199"},
  "output": {"quality": "high", "upload_url": "<可选：你方存储的预签名 PUT 地址>"},
  "callback_url": "https://your.app/hooks/render"
}'

# 4. 查询结果（也可等回调，回调头 X-Zhenyin-Signature: t=时间戳,v1=HMAC-SHA256(secret, "时间戳.请求体")）
curl ${base}/v1/renders/$RID -H "Authorization: Bearer $KEY"`}</pre>
    </section>
  );
}

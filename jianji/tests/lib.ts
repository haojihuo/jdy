import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';

export const BASE = process.env.BASE ?? 'http://127.0.0.1:5174';
export const PUBLIC_HOST = process.env.PUBLIC_HOST ?? '64.83.42.197';
export const FIX = process.env.FIX ?? '/opt/zhenyin/fixtures';
export const OUT = process.env.OUT ?? '/repo/test-results';
export const HOOK_PORT = Number(process.env.HOOK_PORT ?? 5175);
export const HOOK_BASE = `http://${PUBLIC_HOST}:${HOOK_PORT}`;
fs.mkdirSync(OUT, { recursive: true });

export interface TenantCred {
  tenant_id: string;
  api_key: string;
  webhook_secret: string;
}
export const TENANTS: Record<string, TenantCred> = JSON.parse(process.env.TENANTS ?? '{}');

// ---------------- 测试注册与执行 ----------------
interface Case {
  name: string;
  fn: () => Promise<void>;
}
const cases: Case[] = [];
export function test(name: string, fn: () => Promise<void>) {
  cases.push({ name, fn });
}

export class AssertionError extends Error {}
export function assert(cond: unknown, msg: string): asserts cond {
  if (!cond) throw new AssertionError(msg);
}
export function eq<T>(actual: T, expected: T, msg: string) {
  if (actual !== expected) throw new AssertionError(`${msg}：期望 ${JSON.stringify(expected)}，实际 ${JSON.stringify(actual)}`);
}

export const metrics: Record<string, unknown> = {};

export async function run(suite: string) {
  const results: { name: string; ok: boolean; ms: number; error?: string }[] = [];
  console.log(`\n===== ${suite} =====`);
  for (const c of cases) {
    const t0 = Date.now();
    try {
      await c.fn();
      results.push({ name: c.name, ok: true, ms: Date.now() - t0 });
      console.log(`  ✓ ${c.name} (${Date.now() - t0}ms)`);
    } catch (e: any) {
      const msg = String(e?.message ?? e).slice(0, 800);
      results.push({ name: c.name, ok: false, ms: Date.now() - t0, error: msg });
      console.log(`  ✗ ${c.name}\n      ${msg}`);
    }
  }
  const passed = results.filter((r) => r.ok).length;
  console.log(`  ${passed}/${results.length} passed`);
  fs.writeFileSync(path.join(OUT, `${suite}.json`), JSON.stringify({ suite, passed, total: results.length, results, metrics, at: new Date().toISOString() }, null, 2));
  return passed === results.length;
}

// ---------------- HTTP ----------------
export interface Res {
  status: number;
  json: any;
  text: string;
  headers: Headers;
}

export async function api(method: string, p: string, opts: { key?: string; body?: unknown; headers?: Record<string, string>; form?: FormData; cookie?: string; raw?: string } = {}): Promise<Res> {
  const headers: Record<string, string> = { ...(opts.headers ?? {}) };
  if (opts.key) headers.authorization = `Bearer ${opts.key}`;
  if (opts.cookie) headers.cookie = opts.cookie;
  let body: any;
  if (opts.form) body = opts.form;
  else if (opts.raw !== undefined) {
    body = opts.raw;
    headers['content-type'] ??= 'application/json';
  } else if (opts.body !== undefined) {
    body = JSON.stringify(opts.body);
    headers['content-type'] = 'application/json';
  }
  const r = await fetch(p.startsWith('http') ? p : BASE + p, { method, headers, body, redirect: 'manual' });
  const text = await r.text();
  let json: any = null;
  try {
    json = text ? JSON.parse(text) : null;
  } catch {
    /* 非 JSON */
  }
  return { status: r.status, json, text, headers: r.headers };
}

export function fileForm(file: string, fields: Record<string, string> = {}, name?: string): FormData {
  const fd = new FormData();
  for (const [k, v] of Object.entries(fields)) fd.append(k, v);
  fd.append('file', new Blob([fs.readFileSync(file)]), name ?? path.basename(file));
  return fd;
}

export async function uploadAsset(key: string, fixture: string): Promise<any> {
  const r = await api('POST', '/v1/assets', { key, form: fileForm(path.join(FIX, fixture)) });
  assert(r.status === 201, `上传 ${fixture} 失败：${r.status} ${r.text}`);
  return r.json;
}

export async function waitRender(key: string, id: string, timeoutMs = 180_000): Promise<any> {
  const t0 = Date.now();
  for (;;) {
    const r = await api('GET', `/v1/renders/${id}`, { key });
    assert(r.status === 200, `查询任务失败 ${r.status}`);
    if (['succeeded', 'failed', 'canceled'].includes(r.json.status)) return r.json;
    if (Date.now() - t0 > timeoutMs) throw new AssertionError(`等待渲染超时：${id} 状态 ${r.json.status}`);
    await sleep(700);
  }
}

export const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

// ---------------- 编辑器会话 ----------------
export interface EditorSession {
  tpl: string;
  cookie: string;
}
export async function openEditor(link: string): Promise<EditorSession> {
  const u = new URL(link);
  const r = await fetch(BASE + u.pathname, { redirect: 'manual' });
  assert(r.status === 302, `打开编辑链接应返回 302，实际 ${r.status}`);
  const loc = r.headers.get('location') ?? '';
  const tpl = loc.split('/').pop()!;
  const sc = r.headers.get('set-cookie') ?? '';
  const m = /zy_ed=([^;]+)/.exec(sc);
  assert(m, '没有拿到编辑会话 Cookie');
  assert(/HttpOnly/i.test(sc) && /SameSite=Strict/i.test(sc), `Cookie 缺少 HttpOnly / SameSite=Strict：${sc}`);
  return { tpl, cookie: `zy_ed=${m[1]}` };
}
export function ed(s: EditorSession, method: string, sub = '', body?: unknown, extra: Record<string, string> = { 'x-zhenyin-editor': '1' }) {
  return api(method, `/api/editor/${s.tpl}${sub}`, { cookie: s.cookie, body, headers: extra });
}

// ---------------- 模板构造 ----------------
export function textLayer(id: string, text: string, over: Record<string, any> = {}) {
  return {
    id, name: id, type: 'text', text, x: 0.5, y: 0.5, w: 0.8, opacity: 1, rotation: 0,
    time: { in: 0, out: 10, anchor: 'start' }, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 },
    font: { family: 'Noto Sans SC', weight: 700, size: 0.08, color: '#ffffff', align: 'center', line_height: 1.25 },
    stroke: { enabled: true, color: '#000000', width: 0.06 }, shadow: { enabled: false, color: '#00000099' },
    bg: { enabled: false, color: '#000000aa', padding: 0.3, radius: 0.2 }, overflow: 'shrink', min_scale: 0.6, max_lines: 2,
    ...over,
  };
}
export function imageLayer(id: string, src: string, over: Record<string, any> = {}) {
  return {
    id, name: id, type: 'image', src, x: 0.85, y: 0.2, w: 0.15, opacity: 1, rotation: 0, radius: 0,
    time: { in: 0, out: 10, anchor: 'start' }, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 }, ...over,
  };
}
const visualBase = (id: string) => ({
  id, name: id, x: 0.5, y: 0.5, w: 0.2, opacity: 1, rotation: 0,
  time: { in: 0, out: 10, anchor: 'start' }, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 }, loop: { type: 'none', speed: 1 }, sfx: null,
});
export function shapeLayer(id: string, over: Record<string, any> = {}) {
  return { ...visualBase(id), type: 'shape', shape: 'rect', h: 0.1, radius: 0.2, fill: { enabled: true, color: '#2b58dc', color2: null, angle: 0 }, stroke: { enabled: false, color: '#ffffff', width: 0 }, ...over };
}
export function stickerLayer(id: string, over: Record<string, any> = {}) {
  return { ...visualBase(id), type: 'sticker', sticker: 'burst', color: '#ff3b5c', color2: '#ffd23f', label: '', label_color: '#ffffff', ...over };
}
export function qrLayer(id: string, content: string, over: Record<string, any> = {}) {
  return { ...visualBase(id), type: 'qrcode', content, fg: '#000000', bg: '#ffffff', margin: 2, ecl: 'M', w: 0.25, ...over };
}
export function mosaicLayer(id: string, over: Record<string, any> = {}) {
  return { ...visualBase(id), type: 'mosaic', mode: 'pixelate', strength: 50, h: 0.3, w: 0.3, ...over };
}
export function audioTrack(id: string, src: string, over: Record<string, any> = {}) {
  return { id, name: id, src, time: { in: 0, out: 10, anchor: 'start' }, offset: 0, volume: 1, fade_in: 0, fade_out: 0, loop: false, duck: false, ...over };
}
export function bareDoc(over: Record<string, any> = {}) {
  return { schema_version: 1, canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 10 }, variables: [] as any[], layers: [] as any[], audio: { base_volume: 1, normalize: false, tracks: [] as any[] }, ...over };
}

/** 音量统计（dB）：ffmpeg volumedetect */
export function meanVolume(file: string, ss: number, t: number): number {
  const r = spawnSync('ffmpeg', ['-hide_banner', '-nostats', '-ss', String(ss), '-t', String(t), '-i', file, '-vn', '-af', 'volumedetect', '-f', 'null', '-'], { encoding: 'utf8' });
  const m = /mean_volume:\s*(-?[\d.]+|-inf) dB/.exec(r.stderr ?? '');
  assert(m, `volumedetect 没有输出：${(r.stderr ?? '').slice(-300)}`);
  return m[1] === '-inf' ? -200 : Number(m[1]);
}
/** 综合响度（LUFS）：ffmpeg ebur128 */
export function integratedLoudness(file: string): number {
  const r = spawnSync('ffmpeg', ['-hide_banner', '-nostats', '-i', file, '-vn', '-af', 'ebur128', '-f', 'null', '-'], { encoding: 'utf8' });
  const all = [...(r.stderr ?? '').matchAll(/I:\s*(-?[\d.]+) LUFS/g)];
  assert(all.length, '没有响度输出');
  return Number(all[all.length - 1][1]);
}

export function promoDoc(over: Record<string, any> = {}) {
  return {
    schema_version: 1,
    canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 10 },
    variables: [
      { key: 'title', label: '标题', type: 'text', required: true, max_len: 24 },
      { key: 'price', label: '价格', type: 'text', required: false, default: '99', max_len: 8 },
      { key: 'logo', label: 'Logo', type: 'image', required: false, max_len: 50 },
    ],
    layers: [
      textLayer('title', '{{title}}', { y: 0.8, time: { in: 1, out: 8, anchor: 'start' }, enter: { type: 'slide_up', dur: 0.5 }, exit: { type: 'fade', dur: 0.5 } }),
      textLayer('price', '¥{{price}} 起', { x: 0.2, y: 0.2, w: 0.3, font: { family: 'Noto Sans SC', weight: 700, size: 0.06, color: '#161616', align: 'center', line_height: 1.25 }, stroke: { enabled: false, color: '#000000', width: 0 }, bg: { enabled: true, color: '#ffd23f', padding: 0.3, radius: 0.2 }, time: { in: 2, out: 9, anchor: 'start' }, enter: { type: 'zoom', dur: 0.4 } }),
      imageLayer('logo', '{{logo}}'),
    ],
    ...over,
  };
}

/** 建模板 → 写草稿 → 发布，返回 { id, session } */
export async function publishedTemplate(key: string, doc: any = promoDoc(), name = '测试模板') {
  const c = await api('POST', '/v1/templates', { key, body: { name, aspect: doc.canvas.aspect } });
  assert(c.status === 201, `建模板失败 ${c.status} ${c.text}`);
  const s = await openEditor(c.json.editor_url);
  const g = await ed(s, 'GET');
  const sv = await ed(s, 'PUT', '/draft', { doc, rev: g.json.template.rev });
  assert(sv.status === 200, `保存草稿失败 ${sv.status} ${sv.text}`);
  const p = await ed(s, 'POST', '/publish', { rev: sv.json.rev });
  assert(p.status === 200, `发布失败 ${p.status} ${p.text}`);
  return { id: c.json.id as string, session: s, version: p.json.version as number };
}

// ---------------- 媒体工具（运行在带 ffmpeg 的镜像里） ----------------
export function probe(file: string): any {
  const out = execFileSync('ffprobe', ['-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', file]).toString();
  return JSON.parse(out);
}
export async function download(url: string, dest: string) {
  const r = await fetch(url);
  assert(r.ok, `下载失败 ${r.status} ${url}`);
  fs.writeFileSync(dest, Buffer.from(await r.arrayBuffer()));
}
/** 抽取某一时刻的帧为 RGB 原始像素 */
export function frameAt(file: string, t: number, w: number, h: number): Buffer {
  const r = spawnSync('ffmpeg', ['-v', 'error', '-ss', String(t), '-i', file, '-frames:v', '1', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-s', `${w}x${h}`, 'pipe:1'], { maxBuffer: 64 * 1024 * 1024 });
  assert(r.status === 0, `抽帧失败：${r.stderr?.toString()}`);
  return r.stdout;
}
/** 区域内两帧的平均绝对差（0~255） */
export function regionDiff(a: Buffer, b: Buffer, w: number, rect: { x: number; y: number; w: number; h: number }): number {
  let sum = 0;
  let n = 0;
  for (let y = rect.y; y < rect.y + rect.h; y++) {
    for (let x = rect.x; x < rect.x + rect.w; x++) {
      const i = (y * w + x) * 3;
      sum += Math.abs(a[i] - b[i]) + Math.abs(a[i + 1] - b[i + 1]) + Math.abs(a[i + 2] - b[i + 2]);
      n += 3;
    }
  }
  return sum / n;
}

// ---------------- 回调接收与文件服务 ----------------
export interface Hit {
  method: string;
  url: string;
  headers: http.IncomingHttpHeaders;
  body: Buffer;
  at: number;
}
export function startHookServer() {
  const hits: Hit[] = [];
  let failNext = 0;
  const srv = http.createServer((req, res) => {
    const chunks: Buffer[] = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const body = Buffer.concat(chunks);
      hits.push({ method: req.method!, url: req.url!, headers: req.headers, body, at: Date.now() });
      if (req.method === 'GET' && req.url?.startsWith('/fixtures/')) {
        const f = path.join(FIX, path.basename(req.url));
        if (fs.existsSync(f)) {
          res.writeHead(200, { 'content-type': 'application/octet-stream', 'content-length': fs.statSync(f).size });
          fs.createReadStream(f).pipe(res);
          return;
        }
        res.writeHead(404);
        res.end('not found');
        return;
      }
      if (req.method === 'GET' && req.url?.startsWith('/redirect-internal')) {
        res.writeHead(302, { location: 'http://127.0.0.1:5174/healthz' });
        res.end();
        return;
      }
      if (req.url?.startsWith('/hook') && failNext > 0) {
        failNext--;
        res.writeHead(500);
        res.end('fail');
        return;
      }
      res.writeHead(200, { 'content-type': 'application/json' });
      res.end('{"ok":true}');
    });
  });
  srv.listen(HOOK_PORT, '0.0.0.0');
  return {
    hits,
    failNext: (n: number) => (failNext = n),
    close: () => new Promise<void>((r) => srv.close(() => r())),
  };
}

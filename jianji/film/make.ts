/**
 * 用帧印自己的流程出片：上传背景大片 → 建模板（全部文案是图层，品牌名 / 口号是变量）→ 发布 → 调 API 出片 → 下载
 * 换品牌：BRAND=xx SLOGAN=yy 重新执行即可，模板不用改。
 */
import fs from 'node:fs';
import path from 'node:path';

const B = process.env.BASE ?? 'http://127.0.0.1:5174';
const cred = JSON.parse(fs.readFileSync('/opt/zhenyin/demo-tenant.json', 'utf8'));
const KEY = cred.api_key as string;
const BG = process.argv[2] ?? '/repo/film/out/bg.mp4';
const OUTDIR = path.dirname(BG);
const brand = process.env.BRAND ?? '低代码';
const slogan = process.env.SLOGAN ?? '构建未来，从此刻开始';

async function api(method: string, p: string, body?: unknown, headers: Record<string, string> = {}) {
  const isForm = body instanceof FormData;
  const r = await fetch(B + p, {
    method,
    redirect: 'manual',
    headers: { ...(body !== undefined && !isForm ? { 'content-type': 'application/json' } : {}), ...headers },
    body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
  });
  const text = await r.text();
  let json: any = null;
  try {
    json = JSON.parse(text);
  } catch {
    /* 非 JSON */
  }
  if (r.status >= 400) throw new Error(`${method} ${p} → ${r.status} ${text.slice(0, 300)}`);
  return { status: r.status, json, headers: r.headers };
}
const auth = { authorization: `Bearer ${KEY}` };

// ---------- 文字图层 ----------
type Anim = { type: string; dur: number };
let n = 0;
function T(text: string, tin: number, tout: number, o: {
  y?: number; x?: number; w?: number; size?: number; weight?: 400 | 500 | 700; color?: string; family?: string;
  enter?: Anim; exit?: Anim; glow?: string; stroke?: boolean; bg?: string; opacity?: number; overflow?: string; lh?: number;
} = {}) {
  n++;
  return {
    id: `t${n}`, name: text.replace(/\{\{|\}\}/g, '').slice(0, 20), type: 'text', text,
    x: o.x ?? 0.5, y: o.y ?? 0.5, w: o.w ?? 0.86, opacity: o.opacity ?? 1, rotation: 0,
    time: { in: tin, out: tout, anchor: 'start' },
    enter: o.enter ?? { type: 'fade', dur: 0.5 }, exit: o.exit ?? { type: 'fade', dur: 0.4 },
    font: { family: o.family ?? 'Noto Sans SC', weight: o.weight ?? 700, size: o.size ?? 0.08, color: o.color ?? '#ffffff', align: 'center', line_height: o.lh ?? 1.2 },
    stroke: { enabled: !!o.stroke, color: '#000000', width: 0.04 },
    shadow: { enabled: !!o.glow, color: o.glow ?? '#00000000' },
    bg: { enabled: !!o.bg, color: o.bg ?? '#000000', padding: 0.45, radius: 0.18 },
    overflow: o.overflow ?? 'shrink', min_scale: 0.6, max_lines: 2,
  };
}

const layers = [
  // 1 创世
  T('每一行代码', 2.3, 4.5, { size: 0.072, weight: 500, enter: { type: 'fade', dur: 0.9 }, glow: '#3cc8ff66' }),
  T('都曾是一道门槛', 4.6, 6.9, { size: 0.072, weight: 500, enter: { type: 'fade', dur: 0.6 }, glow: '#3cc8ff66' }),
  // 2 代码雨：痛点快切
  T('需求，在排队', 7.3, 9.3, { size: 0.1, enter: { type: 'slide_left', dur: 0.35 }, exit: { type: 'fade', dur: 0.25 }, glow: '#000000cc' }),
  T('工期，在拉长', 9.4, 11.4, { size: 0.1, enter: { type: 'slide_right', dur: 0.35 }, exit: { type: 'fade', dur: 0.25 }, glow: '#000000cc' }),
  T('人才，在稀缺', 11.5, 13.4, { size: 0.1, enter: { type: 'zoom', dur: 0.3 }, exit: { type: 'fade', dur: 0.2 }, glow: '#000000cc' }),
  T('直到——', 14.0, 15.6, { size: 0.065, weight: 500, color: '#bfe9ff', enter: { type: 'typewriter', dur: 0.6 }, exit: { type: 'fade', dur: 0.3 } }),
  // 4 构建：品牌登场
  T('{{brand}}', 16.6, 21.6, { y: 0.4, size: 0.2, enter: { type: 'zoom', dur: 0.7 }, exit: { type: 'fade', dur: 0.6 }, glow: '#00b4ffaa' }),
  T('拖拽，即构建', 18.4, 21.6, { y: 0.6, size: 0.055, weight: 500, color: '#d8f3ff', enter: { type: 'slide_up', dur: 0.6 }, exit: { type: 'fade', dur: 0.6 }, glow: '#000000aa' }),
  T('组件即积木，应用一层层搭起来', 22.2, 26.0, { y: 0.78, size: 0.045, weight: 500, color: '#e6f7ff', enter: { type: 'slide_up', dur: 0.5 }, exit: { type: 'fade', dur: 0.5 }, glow: '#000000cc' }),
  // 5 拼装：能力点
  T('01  可视化建模', 27.4, 30.6, { y: 0.795, size: 0.042, weight: 500, bg: '#0b1630cc', enter: { type: 'slide_up', dur: 0.45 }, exit: { type: 'fade', dur: 0.3 } }),
  T('02  流程编排', 30.8, 34.0, { y: 0.795, size: 0.042, weight: 500, bg: '#0b1630cc', enter: { type: 'slide_up', dur: 0.45 }, exit: { type: 'fade', dur: 0.3 } }),
  T('03  一键发布', 34.2, 37.0, { y: 0.795, size: 0.042, weight: 500, bg: '#0b3020cc', enter: { type: 'slide_up', dur: 0.45 }, exit: { type: 'fade', dur: 0.3 } }),
  // 6 连接
  T('人人都是开发者', 38.4, 42.2, { y: 0.79, size: 0.075, enter: { type: 'slide_up', dur: 0.6 }, exit: { type: 'fade', dur: 0.4 }, glow: '#000000cc' }),
  T('业务与技术，说同一种语言', 42.4, 46.0, { y: 0.79, size: 0.055, weight: 500, color: '#dff4ff', enter: { type: 'fade', dur: 0.6 }, exit: { type: 'fade', dur: 0.3 }, glow: '#000000cc' }),
  // 7 加速
  T('从数月，到数天', 46.8, 50.2, { size: 0.11, enter: { type: 'zoom', dur: 0.5 }, exit: { type: 'zoom', dur: 0.4 }, glow: '#00000099' }),
  T('让创造的速度', 50.4, 52.3, { size: 0.08, weight: 500, enter: { type: 'fade', dur: 0.3 }, exit: { type: 'fade', dur: 0.2 }, glow: '#00000099' }),
  T('追上想象', 52.4, 54.85, { size: 0.13, enter: { type: 'zoom', dur: 0.35 }, exit: { type: 'fade', dur: 0.15 }, glow: '#ff3cc8aa' }),
  // 8 定格
  T('{{brand}}', 55.9, 59.3, { y: 0.52, size: 0.15, enter: { type: 'fade', dur: 1.0 }, exit: { type: 'fade', dur: 0.6 }, glow: '#0090ff99' }),
  T('{{slogan}}', 57.0, 59.3, { y: 0.67, size: 0.045, weight: 400, color: '#a9dcff', enter: { type: 'typewriter', dur: 1.1 }, exit: { type: 'fade', dur: 0.6 } }),
  T('本片画面、配乐与文字均由程序生成 · 文字层由帧印模板渲染', 57.6, 59.3, { y: 0.94, size: 0.018, weight: 400, color: '#8d96a8', enter: { type: 'fade', dur: 0.6 }, exit: { type: 'fade', dur: 0.5 } }),
];

const doc = {
  schema_version: 1,
  canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 60 },
  variables: [
    { key: 'brand', label: '品牌名', type: 'text', required: false, default: '低代码', max_len: 8 },
    { key: 'slogan', label: '片尾口号', type: 'text', required: false, default: '构建未来，从此刻开始', max_len: 20 },
  ],
  layers,
};

async function main() {
  const fd = new FormData();
  fd.append('file', new Blob([fs.readFileSync(BG)]), 'lowcode-bg.mp4');
  const asset = (await api('POST', '/v1/assets', fd, auth)).json;
  console.log('背景素材', asset.id, `${asset.width}x${asset.height}`, `${asset.duration}s`);

  const tpl = (await api('POST', '/v1/templates', { name: '低代码概念片 · 60 秒', aspect: '16:9', editor_expires_in: 604800 }, auth)).json;
  const link = new URL(tpl.editor_url);
  const open = await fetch(B + link.pathname, { redirect: 'manual' });
  const cookie = /zy_ed=[^;]+/.exec(open.headers.get('set-cookie') ?? '')![0];
  const EH = { cookie, 'x-zhenyin-editor': '1' };
  const sfd = new FormData();
  sfd.append('purpose', 'sample');
  sfd.append('file', new Blob([fs.readFileSync(BG)]), 'lowcode-bg.mp4');
  await api('POST', `/api/editor/${tpl.id}/assets`, sfd, EH);
  const g = (await api('GET', `/api/editor/${tpl.id}`, undefined, { cookie })).json;
  const sv = (await api('PUT', `/api/editor/${tpl.id}/draft`, { doc, rev: g.template.rev }, EH)).json;
  const pub = (await api('POST', `/api/editor/${tpl.id}/publish`, { rev: sv.rev }, EH)).json;
  console.log('模板', tpl.id, '已发布 v' + pub.version, pub.warnings.length ? JSON.stringify(pub.warnings) : '');

  const t0 = Date.now();
  let r = (await api('POST', '/v1/renders', { template_id: tpl.id, source: { asset_id: asset.id }, variables: { brand, slogan }, output: { quality: 'high' } }, auth)).json;
  while (r.status === 'queued' || r.status === 'running') {
    await new Promise((res) => setTimeout(res, 2000));
    r = (await api('GET', `/v1/renders/${r.id}`, undefined, auth)).json;
    process.stdout.write(`\r出片 ${r.status} ${Math.round(r.progress * 100)}%   `);
  }
  console.log(`\n出片 ${r.status}，用时 ${((Date.now() - t0) / 1000).toFixed(1)}s`, r.error ? JSON.stringify(r.error) : '');
  if (r.status !== 'succeeded') process.exit(1);
  const out = path.join(OUTDIR, 'lowcode-film.mp4');
  fs.writeFileSync(out, Buffer.from(await (await fetch(r.output.url)).arrayBuffer()));
  fs.writeFileSync(path.join(OUTDIR, 'film.json'), JSON.stringify({ template_id: tpl.id, editor_url: tpl.editor_url, render_id: r.id, output_url: r.output.url, size: r.output.size_bytes }, null, 2));
  console.log('成片', out, `${(r.output.size_bytes / 1048576).toFixed(1)}MB`);
  console.log('EDITOR_URL', tpl.editor_url);
  console.log('OUTPUT_URL', r.output.url);
}
main().catch((e) => {
  console.error(e);
  process.exit(1);
});

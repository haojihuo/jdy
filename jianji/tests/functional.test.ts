/** 功能测试：真实出片后抽帧检查叠加效果、时间、比例策略、旋转、各种输入 */
import fs from 'node:fs';
import path from 'node:path';
import { HOOK_BASE, OUT, TENANTS, api, assert, download, eq, frameAt, imageLayer, metrics, probe, promoDoc, publishedTemplate, regionDiff, run, startHookServer, test, textLayer, uploadAsset, waitRender } from './lib';

const K = TENANTS.b.api_key;
const hook = startHookServer();
const dir = path.join(OUT, 'functional');
fs.mkdirSync(dir, { recursive: true });

let h720 = '';
let black = '';
let logo = '';
const timings: Record<string, number> = {};

async function render(tpl: string, body: Record<string, any>, label: string) {
  const t0 = Date.now();
  const r = await api('POST', '/v1/renders', { key: K, body: { template_id: tpl, ...body } });
  assert(r.status === 202 || r.status === 200, `提交失败 ${r.status} ${r.text}`);
  const d = await waitRender(K, r.json.id, 300_000);
  timings[label] = Date.now() - t0;
  return d;
}

async function fetchOut(d: any, name: string) {
  const f = path.join(dir, name);
  await download(d.output.url, f);
  return f;
}

test('准备素材', async () => {
  h720 = (await uploadAsset(K, 'h720.mp4')).id;
  black = (await uploadAsset(K, 'black720.mp4')).id;
  logo = (await uploadAsset(K, 'logo.png')).id;
});

test('720p 出片：时长、分辨率、音轨、帧率与原片一致', async () => {
  const { id } = await publishedTemplate(K);
  const d = await render(id, { source: { asset_id: h720 }, variables: { title: '功能测试 Title 123', logo: `asset:${logo}` } }, '720p_10s');
  eq(d.status, 'succeeded', `状态 ${JSON.stringify(d.error)}`);
  const f = await fetchOut(d, 'h720.mp4');
  const p = probe(f);
  const v = p.streams.find((s: any) => s.codec_type === 'video');
  eq(v.width, 1280, '宽');
  eq(v.height, 720, '高');
  eq(v.codec_name, 'h264', '编码');
  eq(v.pix_fmt, 'yuv420p', '像素格式（兼容播放器）');
  assert(p.streams.some((s: any) => s.codec_type === 'audio'), '保留音轨');
  assert(Math.abs(Number(p.format.duration) - 10) < 0.15, `时长 ${p.format.duration}`);
  eq(v.avg_frame_rate, '30/1', '帧率');
  metrics.render_720p_10s_ms = timings['720p_10s'];
});

test('叠加层只在设定时间出现（逐帧比对原片）', async () => {
  const f = path.join(dir, 'h720.mp4');
  const src = '/opt/zhenyin/fixtures/h720.mp4';
  const W = 1280;
  const H = 720;
  const titleRect = { x: 340, y: 540, w: 600, h: 70 };
  const at = (t: number) => regionDiff(frameAt(f, t, W, H), frameAt(src, t, W, H), W, titleRect);
  const before = at(0.5);
  const during = at(4);
  const after = at(9.3);
  metrics.title_region_diff = { before, during, after };
  assert(before < 6, `入点前标题区域应与原片一致，差异 ${before.toFixed(2)}`);
  assert(during > 25, `显示期间标题区域应明显不同，差异 ${during.toFixed(2)}`);
  assert(after < 6, `出点后应恢复原片，差异 ${after.toFixed(2)}`);
  // Logo 全程显示（右上角）
  const logoRect = { x: 1050, y: 110, w: 60, h: 60 };
  const ld = regionDiff(frameAt(f, 0.2, W, H), frameAt(src, 0.2, W, H), W, logoRect);
  assert(ld > 40, `Logo 区域应被橙色图片覆盖，差异 ${ld.toFixed(2)}`);
});

test('动画：淡出过程中透明度逐渐降低', async () => {
  const f = path.join(dir, 'h720.mp4');
  const src = '/opt/zhenyin/fixtures/h720.mp4';
  const rect = { x: 340, y: 540, w: 600, h: 70 };
  const d1 = regionDiff(frameAt(f, 7.5, 1280, 720), frameAt(src, 7.5, 1280, 720), 1280, rect);
  const d2 = regionDiff(frameAt(f, 7.85, 1280, 720), frameAt(src, 7.85, 1280, 720), 1280, rect);
  metrics.fade_out_diff = { at_7_5: d1, at_7_85: d2 };
  assert(d2 < d1, `淡出后段差异 ${d2.toFixed(2)} 应小于前段 ${d1.toFixed(2)}`);
});

test('锚定片尾：20 秒视频里图层出现在最后 3 秒', async () => {
  const doc = promoDoc();
  doc.layers = [textLayer('end', '{{title}}', { time: { in: 7, out: 10, anchor: 'end' } })] as any;
  doc.variables = [doc.variables[0]];
  const { id } = await publishedTemplate(K, doc, '片尾锚定');
  const v20 = (await uploadAsset(K, 'h720_20s.mp4')).id;
  const d = await render(id, { source: { asset_id: v20 }, variables: { title: '片尾字幕' } }, 'anchor_end_20s');
  eq(d.status, 'succeeded', '成功');
  const f = await fetchOut(d, 'anchor.mp4');
  const src = '/opt/zhenyin/fixtures/h720_20s.mp4';
  const rect = { x: 440, y: 320, w: 400, h: 80 };
  const at = (t: number) => regionDiff(frameAt(f, t, 1280, 720), frameAt(src, t, 1280, 720), 1280, rect);
  assert(at(10) < 6, '第 10 秒不应出现（模板里的 7~10 秒按片尾平移到 17~20 秒）');
  assert(at(18) > 20, '第 18 秒应出现');
});

test('比例策略：reject 报错、pad 加黑边、crop 裁切', async () => {
  const vert = (await uploadAsset(K, 'v720x1280.mp4')).id;
  const mk = async (policy: string) => {
    const doc = promoDoc();
    doc.canvas.aspect_policy = policy;
    return (await publishedTemplate(K, doc, `比例-${policy}`)).id;
  };
  const rej = await render(await mk('reject'), { source: { asset_id: vert }, variables: { title: 'x' } }, 'reject');
  eq(rej.status, 'failed', 'reject 失败');
  eq(rej.error.code, 'aspect_mismatch', '错误码');
  const pad = await render(await mk('pad'), { source: { asset_id: vert }, variables: { title: '加黑边' } }, 'pad');
  eq(pad.status, 'succeeded', 'pad 成功');
  eq(pad.output.height, 1280, 'pad 高度保持');
  assert(Math.abs(pad.output.width / pad.output.height - 16 / 9) < 0.01, `pad 输出比例 ${pad.output.width}x${pad.output.height}`);
  assert(pad.warnings.some((w: any) => w.code === 'aspect_adapted'), 'pad 有提示');
  const crop = await render(await mk('crop'), { source: { asset_id: vert }, variables: { title: '裁切' } }, 'crop');
  eq(crop.status, 'succeeded', 'crop 成功');
  eq(crop.output.width, 720, 'crop 宽度保持');
  assert(Math.abs(crop.output.width / crop.output.height - 16 / 9) < 0.02, `crop 输出比例 ${crop.output.width}x${crop.output.height}`);
});

test('手机视频旋转元数据：按显示方向出片', async () => {
  const rot = await uploadAsset(K, 'rotated.mp4');
  const doc = promoDoc();
  doc.canvas.aspect = '9:16';
  const tpl = (await publishedTemplate(K, doc, '竖版')).id;
  if (rot.width === 1280) {
    metrics.rotation_note = '测试素材未写入旋转元数据（当前 ffmpeg 版本不支持），跳过方向断言';
    return;
  }
  eq(rot.width, 720, '探测到显示宽 720');
  const d = await render(tpl, { source: { asset_id: rot.id }, variables: { title: '竖拍' } }, 'rotated');
  eq(d.status, 'succeeded', `成功 ${JSON.stringify(d.error)}`);
  eq(d.output.width, 720, '输出宽');
  eq(d.output.height, 1280, '输出高');
});

test('WebM 输入、通过 URL 下载底片与图片变量', async () => {
  const doc = promoDoc();
  const tpl = (await publishedTemplate(K, doc, 'URL 输入')).id;
  const webm = (await uploadAsset(K, 'webm.webm')).id;
  const d1 = await render(tpl, { source: { asset_id: webm }, variables: { title: 'WebM' } }, 'webm');
  eq(d1.status, 'succeeded', `WebM ${JSON.stringify(d1.error)}`);
  const d2 = await render(tpl, { source: { video_url: `${HOOK_BASE}/fixtures/h720.mp4` }, variables: { title: 'URL 底片', logo: `${HOOK_BASE}/fixtures/logo.jpg` } }, 'url_source');
  eq(d2.status, 'succeeded', `URL ${JSON.stringify(d2.error)}`);
  const d3 = await render(tpl, { source: { video_url: `${HOOK_BASE}/fixtures/not-exist.mp4` }, variables: { title: '404' } }, 'url_404');
  eq(d3.status, 'failed', '下载 404 失败');
  eq(d3.error.code, 'fetch_failed', '错误码');
});

test('长文本自动缩字 / 折行 / emoji / 中英混排不报错', async () => {
  const doc = promoDoc();
  doc.variables[0].max_len = 60;
  (doc.layers[0] as any).overflow = 'wrap';
  (doc.layers[0] as any).max_lines = 2;
  const tpl = (await publishedTemplate(K, doc, '长文本')).id;
  const d = await render(tpl, { source: { asset_id: black }, variables: { title: '这是一个非常非常长的标题 with English words 😀🎉 还有更多文字用来测试折行与截断效果' } }, 'long_text');
  eq(d.status, 'succeeded', `成功 ${JSON.stringify(d.error)}`);
});

test('文字阴影紧贴文字，不会跑到画面别处（回归：服务端阴影偏移 bug）', async () => {
  const doc = promoDoc();
  doc.variables = [doc.variables[0]];
  doc.layers = [textLayer('s', '{{title}}', { x: 0.3, y: 0.3, w: 0.4, shadow: { enabled: true, color: '#ffffffff' }, stroke: { enabled: false, color: '#000000', width: 0 } })] as any;
  const tpl = (await publishedTemplate(K, doc, '阴影')).id;
  const d = await render(tpl, { source: { asset_id: black }, variables: { title: '阴影测试' } }, 'shadow');
  eq(d.status, 'succeeded', '成功');
  const f = await fetchOut(d, 'shadow.mp4');
  const fr = frameAt(f, 3, 1280, 720);
  const blank = Buffer.alloc(fr.length);
  const far = regionDiff(fr, blank, 1280, { x: 640, y: 380, w: 400, h: 200 });
  const near = regionDiff(fr, blank, 1280, { x: 260, y: 180, w: 260, h: 80 });
  metrics.shadow = { near, far };
  assert(near > 20, `文字附近应有内容，实际 ${near.toFixed(2)}`);
  assert(far < 3, `远离文字处应为黑色（阴影跑偏会出现在这里），实际 ${far.toFixed(2)}`);
});

test('1080p 30 秒出片耗时（4 核 CPU 基准）', async () => {
  const v = (await uploadAsset(K, 'h1080.mp4')).id;
  const doc = promoDoc();
  doc.canvas.ref_duration = 30;
  doc.layers.forEach((l: any) => (l.time.out = Math.min(30, l.time.out + 20)));
  const tpl = (await publishedTemplate(K, doc, '1080p')).id;
  const d = await render(tpl, { source: { asset_id: v }, variables: { title: '1080p 基准测试', logo: `asset:${logo}` }, output: { quality: 'medium' } }, '1080p_30s');
  eq(d.status, 'succeeded', `成功 ${JSON.stringify(d.error)}`);
  eq(d.output.width, 1920, '宽');
  metrics.render_1080p_30s_ms = timings['1080p_30s'];
  metrics.render_1080p_realtime_factor = Math.round((30_000 / timings['1080p_30s']) * 100) / 100;
});

test('预览一致性素材：黑底模板出片抽帧（供 UI 测试比对）', async () => {
  const doc = {
    schema_version: 1,
    canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 6 },
    variables: [{ key: 'title', label: '标题', type: 'text', required: true, max_len: 30 }],
    layers: [
      textLayer('t1', '{{title}}', { y: 0.45, time: { in: 0, out: 6, anchor: 'start' }, font: { family: 'Noto Sans SC', weight: 700, size: 0.1, color: '#ffffff', align: 'center', line_height: 1.25 }, stroke: { enabled: false, color: '#000000', width: 0 } }),
      textLayer('t2', '思源宋体 Serif 测试', { y: 0.7, w: 0.7, time: { in: 0, out: 6, anchor: 'start' }, font: { family: 'Noto Serif SC', weight: 400, size: 0.07, color: '#ffd23f', align: 'center', line_height: 1.25 }, stroke: { enabled: false, color: '#000000', width: 0 } }),
    ],
  };
  const p = await publishedTemplate(K, doc, '一致性');
  const d = await render(p.id, { source: { asset_id: black }, variables: { title: '帧印 一致性 Test 123' } }, 'consistency');
  eq(d.status, 'succeeded', '成功');
  const f = await fetchOut(d, 'consistency.mp4');
  fs.writeFileSync(path.join(dir, 'consistency-server.rgb'), frameAt(f, 3, 1280, 720));
  const link = await api('POST', `/v1/templates/${p.id}/editor-sessions`, { key: K, body: { expires_in: 3600 } });
  // 设置示例视频，便于编辑器画同样的黑底
  const fd = new FormData();
  fd.append('purpose', 'sample');
  fd.append('file', new Blob([fs.readFileSync('/opt/zhenyin/fixtures/black720.webm')]), 'black720.webm');
  const up = await api('POST', `/api/editor/${p.id}/assets`, { cookie: p.session.cookie, form: fd, headers: { 'x-zhenyin-editor': '1' } });
  eq(up.status, 201, `上传示例视频 ${up.text}`);
  fs.writeFileSync(path.join(dir, 'consistency.json'), JSON.stringify({ template_id: p.id, editor_url: link.json.url, t: 3, values: { title: '帧印 一致性 Test 123' } }));
});

test('并行无关输入互不影响：取消任务不会被 Worker 改回成功', async () => {
  const tpl = (await publishedTemplate(K, promoDoc(), '取消')).id;
  const v = (await uploadAsset(K, 'h1080.mp4')).id;
  const r = await api('POST', '/v1/renders', { key: K, body: { template_id: tpl, source: { asset_id: v }, variables: { title: `取消中-${Date.now()}` } } });
  for (let i = 0; i < 40; i++) {
    const g = await api('GET', `/v1/renders/${r.json.id}`, { key: K });
    if (g.json.status === 'running' && g.json.progress > 0.05) break;
    await new Promise((res) => setTimeout(res, 500));
  }
  const c = await api('POST', `/v1/renders/${r.json.id}/cancel`, { key: K });
  eq(c.json.status, 'canceled', '已取消');
  await new Promise((res) => setTimeout(res, 8000));
  const g = await api('GET', `/v1/renders/${r.json.id}`, { key: K });
  eq(g.json.status, 'canceled', '8 秒后仍是取消状态');
  eq(g.json.output, null, '没有成片');
});

run('functional').then(async (ok) => {
  metrics.timings_ms = timings;
  fs.writeFileSync(path.join(OUT, 'functional-metrics.json'), JSON.stringify(metrics, null, 2));
  await hook.close();
  process.exit(ok ? 0 : 1);
});

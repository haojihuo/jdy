/** 接口测试：覆盖全部公开 API 与编辑器 API 的正常路径和主要错误码 */
import crypto from 'node:crypto';
import path from 'node:path';
import { BASE, FIX, HOOK_BASE, TENANTS, api, assert, ed, eq, fileForm, openEditor, promoDoc, publishedTemplate, run, sleep, startHookServer, test, uploadAsset, waitRender } from './lib';

const A = TENANTS.a.api_key;
const hook = startHookServer();
let tpl = '';
let video = '';
let logo = '';

test('健康检查', async () => {
  const r = await api('GET', '/healthz');
  eq(r.status, 200, '状态码');
  eq(r.json.ok, true, 'ok');
});

test('POST /v1/templates 创建模板并返回编辑链接', async () => {
  const r = await api('POST', '/v1/templates', { key: A, body: { name: '接口测试模板', aspect: '16:9' } });
  eq(r.status, 201, '状态码');
  assert(/^tpl_/.test(r.json.id), 'id 前缀');
  assert(/\/e\/[A-Za-z0-9_-]{20,}$/.test(r.json.editor_url), `editor_url 格式：${r.json.editor_url}`);
  assert(new Date(r.json.editor_url_expires_at).getTime() > Date.now(), '过期时间在未来');
  eq(r.json.latest_version, null, '新模板未发布');
  tpl = r.json.id;
});

test('POST /v1/templates 参数校验', async () => {
  const r = await api('POST', '/v1/templates', { key: A, body: { name: 'x', aspect: '21:9' } });
  eq(r.status, 400, '非法比例');
  eq(r.json.error.code, 'invalid_request', '错误码');
});

test('GET /v1/templates 列表与详情', async () => {
  const l = await api('GET', '/v1/templates?limit=5', { key: A });
  eq(l.status, 200, '列表状态码');
  assert(l.json.data.some((t: any) => t.id === tpl), '列表包含新模板');
  const d = await api('GET', `/v1/templates/${tpl}`, { key: A });
  eq(d.status, 200, '详情状态码');
  eq(d.json.name, '接口测试模板', '名称');
});

test('POST /v1/templates/:id/editor-sessions 签发新链接（含只读）', async () => {
  const r = await api('POST', `/v1/templates/${tpl}/editor-sessions`, { key: A, body: { expires_in: 600, mode: 'view' } });
  eq(r.status, 201, '状态码');
  eq(r.json.mode, 'view', '只读');
  const exp = new Date(r.json.expires_at).getTime() - Date.now();
  assert(exp > 500_000 && exp < 700_000, `有效期约 600 秒，实际 ${exp}`);
});

test('编辑器：打开链接 → 读取 → 保存草稿 → 发布', async () => {
  const link = await api('POST', `/v1/templates/${tpl}/editor-sessions`, { key: A, body: {} });
  const s = await openEditor(link.json.url);
  eq(s.tpl, tpl, '重定向到对应模板');
  const g = await ed(s, 'GET');
  eq(g.status, 200, '读取');
  eq(g.json.session.mode, 'edit', '编辑模式');
  const sv = await ed(s, 'PUT', '/draft', { doc: promoDoc(), rev: g.json.template.rev, name: '接口测试模板（已编辑）' });
  eq(sv.status, 200, `保存 ${sv.text}`);
  eq(sv.json.rev, g.json.template.rev + 1, 'rev +1');
  const p = await ed(s, 'POST', '/publish', { rev: sv.json.rev });
  eq(p.status, 200, `发布 ${p.text}`);
  eq(p.json.version, 1, '版本号');
  const d = await api('GET', `/v1/templates/${tpl}`, { key: A });
  eq(d.json.latest_version, 1, '最新版本');
  eq(d.json.name, '接口测试模板（已编辑）', '名称已更新');
  const keys = d.json.variables.map((v: any) => v.key).join(',');
  eq(keys, 'title,price,logo', '变量 schema');
  eq(d.json.variables.find((v: any) => v.key === 'price').required, false, '有默认值的变量不是必填');
});

test('编辑器：结构非法的草稿被拒绝（422）', async () => {
  const link = await api('POST', `/v1/templates/${tpl}/editor-sessions`, { key: A, body: {} });
  const s = await openEditor(link.json.url);
  const g = await ed(s, 'GET');
  const bad = promoDoc();
  (bad.layers[0] as any).font.color = 'javascript:alert(1)';
  const r = await ed(s, 'PUT', '/draft', { doc: bad, rev: g.json.template.rev });
  eq(r.status, 422, '状态码');
  eq(r.json.error.code, 'invalid_template', '错误码');
});

test('编辑器：引用不存在变量时不能发布', async () => {
  const link = await api('POST', `/v1/templates/${tpl}/editor-sessions`, { key: A, body: {} });
  const s = await openEditor(link.json.url);
  const g = await ed(s, 'GET');
  const d = promoDoc();
  (d.layers[0] as any).text = '{{missing}}';
  const sv = await ed(s, 'PUT', '/draft', { doc: d, rev: g.json.template.rev });
  const p = await ed(s, 'POST', '/publish', { rev: sv.json.rev });
  eq(p.status, 422, '状态码');
  eq(p.json.error.code, 'template_errors', '错误码');
  // 恢复
  const g2 = await ed(s, 'GET');
  await ed(s, 'PUT', '/draft', { doc: promoDoc(), rev: g2.json.template.rev });
});

test('GET /v1/templates/:id/versions 版本列表与快照', async () => {
  const l = await api('GET', `/v1/templates/${tpl}/versions`, { key: A });
  eq(l.status, 200, '状态码');
  eq(l.json.data[0].version, 1, '版本 1');
  const v = await api('GET', `/v1/templates/${tpl}/versions/1`, { key: A });
  eq(v.json.doc.layers.length, 3, '快照内容');
  const nf = await api('GET', `/v1/templates/${tpl}/versions/99`, { key: A });
  eq(nf.status, 404, '不存在的版本');
});

test('POST /v1/assets 上传视频与图片', async () => {
  const v = await uploadAsset(A, 'h720.mp4');
  eq(v.kind, 'video', '视频');
  eq(v.width, 1280, '宽');
  eq(v.height, 720, '高');
  assert(Math.abs(v.duration - 10) < 0.2, `时长 ${v.duration}`);
  video = v.id;
  const i = await uploadAsset(A, 'logo.png');
  eq(i.kind, 'image', '图片');
  eq(i.width, 400, '图片宽');
  logo = i.id;
  const j = await uploadAsset(A, 'logo.jpg');
  eq(j.mime, 'image/jpeg', 'JPEG');
  const g = await api('GET', `/v1/assets/${video}`, { key: A });
  eq(g.status, 200, '查询素材');
  const signed = await fetch(g.json.url, { method: 'GET', headers: { range: 'bytes=0-99' } });
  eq(signed.status, 206, '签名链接支持 Range');
});

test('POST /v1/renders 出片成功并回调（签名可校验）', async () => {
  const r = await api('POST', '/v1/renders', {
    key: A,
    headers: { 'idempotency-key': `api-${Date.now()}` },
    body: { template_id: tpl, source: { asset_id: video }, variables: { title: '双十一 限时首发', logo: `asset:${logo}` }, callback_url: `${HOOK_BASE}/hook/ok`, metadata: { org_id: 'org_42' } },
  });
  eq(r.status, 202, `状态码 ${r.text}`);
  eq(r.json.status, 'queued', '排队');
  const done = await waitRender(A, r.json.id);
  eq(done.status, 'succeeded', `结果 ${JSON.stringify(done.error)}`);
  eq(done.metadata.org_id, 'org_42', 'metadata 原样返回');
  assert(done.output.url.startsWith('http'), '有成片链接');
  eq(done.output.width, 1280, '成片宽');
  // 回调
  let hit;
  for (let i = 0; i < 30 && !hit; i++) {
    hit = hook.hits.find((h) => h.url === '/hook/ok' && JSON.parse(h.body.toString()).data.id === r.json.id);
    if (!hit) await sleep(500);
  }
  assert(hit, '收到回调');
  const sig = String(hit.headers['x-zhenyin-signature']);
  const m = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(sig);
  assert(m, `签名头格式 ${sig}`);
  const expect = crypto.createHmac('sha256', TENANTS.a.webhook_secret).update(`${m[1]}.${hit.body.toString()}`).digest('hex');
  eq(m[2], expect, 'HMAC 签名');
  eq(hit.headers['x-zhenyin-event'], 'render.succeeded', '事件类型');
});

test('POST /v1/renders 变量校验：缺必填、超长、类型错误', async () => {
  const base = { template_id: tpl, source: { asset_id: video } };
  const miss = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: {} } });
  eq(miss.status, 422, '缺必填');
  eq(miss.json.error.details[0].code, 'missing', '错误细节');
  const long = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: { title: '长'.repeat(25) } } });
  eq(long.status, 422, '超长');
  eq(long.json.error.details[0].code, 'too_long', '错误细节');
  const typ = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: { title: ['数组'] } } });
  eq(typ.status, 422, '类型错误');
  const img = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: { title: 'x', logo: 'ftp://a/b.png' } } });
  eq(img.status, 422, '图片变量格式');
});

test('POST /v1/renders 来源校验', async () => {
  const both = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: { asset_id: video, video_url: 'https://a.com/a.mp4' }, variables: { title: 'x' } } });
  eq(both.status, 400, '同时提供两种来源');
  const none = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: {}, variables: { title: 'x' } } });
  eq(none.status, 400, '没有来源');
  const img = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: { asset_id: logo }, variables: { title: 'x' } } });
  eq(img.status, 422, '图片素材当底片');
});

test('POST /v1/renders 未发布模板返回 409，不存在模板 404', async () => {
  const c = await api('POST', '/v1/templates', { key: A, body: { name: '未发布' } });
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: c.json.id, source: { asset_id: video }, variables: {} } });
  eq(r.status, 409, '未发布');
  eq(r.json.error.code, 'template_not_published', '错误码');
  const nf = await api('POST', '/v1/renders', { key: A, body: { template_id: 'tpl_nope', source: { asset_id: video } } });
  eq(nf.status, 404, '不存在');
});

test('POST /v1/renders 指定历史版本', async () => {
  const link = await api('POST', `/v1/templates/${tpl}/editor-sessions`, { key: A, body: {} });
  const s = await openEditor(link.json.url);
  const g = await ed(s, 'GET');
  const d2 = promoDoc();
  d2.variables.push({ key: 'extra', label: '新增', type: 'text', required: true, max_len: 10 } as any);
  (d2.layers[1] as any).text = '{{extra}}';
  const sv = await ed(s, 'PUT', '/draft', { doc: d2, rev: g.json.template.rev });
  const p = await ed(s, 'POST', '/publish', { rev: sv.json.rev });
  eq(p.json.version, 2, '发布 v2');
  const v1 = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: '锁定 v1' } } });
  eq(v1.status, 202, `锁定 v1 不需要 extra：${v1.text}`);
  eq(v1.json.version, 1, '版本 1');
  const v2 = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: { asset_id: video }, variables: { title: '最新版' } } });
  eq(v2.status, 422, '最新版要求 extra');
  await api('POST', `/v1/renders/${v1.json.id}/cancel`, { key: A });
});

test('POST /v1/renders/:id/cancel 取消与重复取消', async () => {
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: `取消-${Date.now()}` } } });
  const c = await api('POST', `/v1/renders/${r.json.id}/cancel`, { key: A });
  eq(c.status, 200, '取消');
  eq(c.json.status, 'canceled', '状态');
  const again = await api('POST', `/v1/renders/${r.json.id}/cancel`, { key: A });
  eq(again.status, 409, '重复取消');
  eq(again.json.error.code, 'not_cancelable', '错误码');
});

test('POST /v1/renders/batch 部分成功', async () => {
  const r = await api('POST', '/v1/renders/batch', {
    key: A,
    body: {
      items: [
        { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: `批量1-${Date.now()}` }, idempotency_key: `b1-${Date.now()}` },
        { template_id: tpl, version: 1, source: { asset_id: video }, variables: {} },
        { template_id: 'tpl_nope', source: { asset_id: video } },
      ],
    },
  });
  eq(r.status, 207, '状态码');
  eq(r.json.data[0].ok, true, '第 1 条成功');
  eq(r.json.data[1].error.code, 'invalid_variables', '第 2 条缺变量');
  eq(r.json.data[2].error.code, 'template_not_found', '第 3 条模板不存在');
  await api('POST', `/v1/renders/${r.json.data[0].render.id}/cancel`, { key: A });
  const big = await api('POST', '/v1/renders/batch', { key: A, body: { items: Array.from({ length: 101 }, () => ({})) } });
  eq(big.status, 400, '超过 100 条');
});

test('GET /v1/renders 列表与过滤', async () => {
  const l = await api('GET', '/v1/renders?status=succeeded&limit=5', { key: A });
  eq(l.status, 200, '状态码');
  assert(l.json.data.every((x: any) => x.status === 'succeeded'), '过滤生效');
  const bad = await api('GET', '/v1/renders?status=hacked', { key: A });
  eq(bad.status, 400, '非法过滤值');
});

test('结果缓存：相同输入秒回', async () => {
  const body = { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: '缓存测试' } };
  const r1 = await api('POST', '/v1/renders', { key: A, body });
  const d1 = await waitRender(A, r1.json.id);
  eq(d1.status, 'succeeded', '首次成功');
  const t0 = Date.now();
  const r2 = await api('POST', '/v1/renders', { key: A, body });
  eq(r2.json.status, 'succeeded', '直接成功');
  eq(r2.json.cached, true, '标记为缓存');
  assert(Date.now() - t0 < 1000, '1 秒内返回');
  assert(r2.json.id !== r1.json.id, '新的任务 ID');
});

test('推送到调用方存储（预签名 PUT）', async () => {
  const r = await api('POST', '/v1/renders', {
    key: A,
    body: { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: `推送-${Date.now()}` }, output: { quality: 'low', upload_url: `${HOOK_BASE}/upload/out.mp4?sig=abc`, upload_headers: { 'x-oss-meta-org': '42' } } },
  });
  eq(r.status, 202, `提交 ${r.text}`);
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'succeeded', '成功');
  eq(d.delivery.status, 'delivered', `推送状态 ${JSON.stringify(d.delivery)}`);
  const put = hook.hits.find((h) => h.method === 'PUT' && h.url.startsWith('/upload/out.mp4'));
  assert(put, '收到 PUT');
  eq(put.body.length, d.output.size_bytes, '推送字节数与成片一致');
  eq(put.headers['x-oss-meta-org'], '42', '自定义头透传');
  eq(put.headers['content-type'], 'video/mp4', 'Content-Type');
  const badHdr = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: 'x' }, output: { upload_url: `${HOOK_BASE}/u`, upload_headers: { authorization: 'Bearer x' } } } });
  eq(badHdr.status, 400, '禁止透传 Authorization 头');
});

test('回调失败自动重试', async () => {
  hook.failNext(1);
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, version: 1, source: { asset_id: video }, variables: { title: '缓存测试' }, callback_url: `${HOOK_BASE}/hook/retry` } });
  // 命中缓存，立即入回调队列
  let hits: any[] = [];
  for (let i = 0; i < 40; i++) {
    hits = hook.hits.filter((h) => h.url === '/hook/retry');
    if (hits.length >= 2) break;
    await sleep(1000);
  }
  assert(hits.length >= 2, `应至少投递 2 次（第一次 500），实际 ${hits.length}`);
  eq(hits[0].headers['x-zhenyin-delivery'], hits[1].headers['x-zhenyin-delivery'], '重试使用同一投递 ID，便于去重');
  void r;
});

test('DELETE /v1/templates/:id 软删除并吊销编辑链接', async () => {
  const c = await api('POST', '/v1/templates', { key: A, body: { name: '待删除' } });
  const del = await api('DELETE', `/v1/templates/${c.json.id}`, { key: A });
  eq(del.status, 204, '删除');
  const g = await api('GET', `/v1/templates/${c.json.id}`, { key: A });
  eq(g.status, 404, '删除后不可见');
  const u = new URL(c.json.editor_url);
  const e = await api('GET', u.pathname);
  eq(e.status, 410, '编辑链接失效');
});

test('POST /v1/templates/:id/duplicate 复制模板', async () => {
  const r = await api('POST', `/v1/templates/${tpl}/duplicate`, { key: A, body: { name: '副本' } });
  eq(r.status, 201, '状态码');
  eq(r.json.name, '副本', '名称');
  eq(r.json.latest_version, null, '副本未发布');
});

test('音频素材：上传 MP3 / M4A / WAV，按类型筛选，编辑器素材列表包含音频', async () => {
  const ids: string[] = [];
  for (const [f, d] of [['tone.mp3', 4], ['tone.m4a', 3], ['tone.wav', 2]] as const) {
    const a = await uploadAsset(A, f);
    eq(a.kind, 'audio', `${f} 类型`);
    assert(Math.abs(a.duration - d) < 0.15, `${f} 时长 ${a.duration}`);
    eq(a.width, null, '音频没有宽高');
    ids.push(a.id);
  }
  const list = await api('GET', '/v1/assets?kind=audio&limit=50', { key: A });
  eq(list.status, 200, '列表');
  assert(ids.every((id) => list.json.data.some((x: any) => x.id === id)), '筛选结果包含刚上传的音频');
  assert(list.json.data.every((x: any) => x.kind === 'audio'), '只返回音频');
  const t = await api('POST', '/v1/templates', { key: A, body: { name: '音频素材' } });
  const s = await openEditor(t.json.editor_url);
  const ea = await ed(s, 'GET', '/assets');
  assert(ea.json.data.some((x: any) => x.id === ids[0]), '编辑器素材列表包含音频');
  const up = await api('POST', `/api/editor/${t.json.id}/assets`, { cookie: s.cookie, form: fileForm(path.join(FIX, 'tone.wav'), { purpose: 'audio' }), headers: { 'x-zhenyin-editor': '1' } });
  eq(up.status, 201, `编辑器上传音频 ${up.text}`);
  eq(up.json.kind, 'audio', '类型');
});

test('内置音频：全部可下载，为 48k 立体声 WAV，可缓存', async () => {
  for (const id of ['sfx_ding', 'sfx_pop', 'sfx_whoosh', 'sfx_click', 'sfx_impact', 'sfx_coin', 'sfx_sparkle', 'sfx_riser', 'bgm_bright', 'bgm_tech', 'bgm_warm']) {
    const r = await fetch(`${BASE}/lib/${id}.wav`);
    eq(r.status, 200, id);
    const b = Buffer.from(await r.arrayBuffer());
    eq(b.toString('ascii', 8, 12), 'WAVE', `${id} 格式`);
    eq(b.readUInt32LE(24), 48000, `${id} 采样率`);
    assert(/max-age=\d+/.test(r.headers.get('cache-control') ?? ''), '可缓存');
  }
});

test('旧结构草稿（没有音频 / 循环动画字段）仍可保存、读取并补齐默认值', async () => {
  const t = await api('POST', '/v1/templates', { key: A, body: { name: '旧结构' } });
  const s = await openEditor(t.json.editor_url);
  const g = await ed(s, 'GET');
  const old: any = promoDoc();
  delete old.audio;
  const sv = await ed(s, 'PUT', '/draft', { doc: old, rev: g.json.template.rev });
  eq(sv.status, 200, `保存 ${sv.text}`);
  const g2 = await ed(s, 'GET');
  eq(g2.json.template.doc.audio.tracks.length, 0, '补齐 audio');
  eq(g2.json.template.doc.layers[0].loop.type, 'none', '补齐 loop');
});

test('音频变量出现在对外变量说明里；出片结果标明音轨与编码器', async () => {
  const doc: any = promoDoc();
  doc.variables.push({ key: 'music', label: '背景音乐', type: 'audio', required: false, max_len: 50 });
  doc.audio = { base_volume: 0.5, normalize: false, tracks: [{ id: 'a1', name: '背景', src: '{{music}}', time: { in: 0, out: 10, anchor: 'start' }, loop: true }] };
  const p = await publishedTemplate(A, doc, '音频变量说明');
  const info = await api('GET', `/v1/templates/${p.id}`, { key: A });
  const v = info.json.variables.find((x: any) => x.key === 'music');
  eq(v.type, 'audio', '变量类型');
  eq(v.required, false, '可选');
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: p.id, source: { asset_id: video }, variables: { title: '音频', music: 'lib:bgm_warm' } } });
  eq(r.status, 202, r.text);
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'succeeded', JSON.stringify(d.error));
  eq(d.output.has_audio, true, '有音轨');
  assert(['libx264', 'h264_nvenc'].includes(d.output.encoder), `编码器 ${d.output.encoder}`);
  const bad = await api('POST', '/v1/renders', { key: A, body: { template_id: p.id, source: { asset_id: video }, variables: { title: '音频', music: 'lib:not_exist' } } });
  eq(bad.status, 422, '不存在的内置音频');
});

test('错误响应格式统一，未知路由 404', async () => {
  const r = await api('GET', '/v1/nothing', { key: A });
  eq(r.status, 404, '状态码');
  assert(r.json.error.code && r.json.error.message, '统一错误格式');
});

run('api').then(async (ok) => {
  await hook.close();
  process.exit(ok ? 0 : 1);
});
